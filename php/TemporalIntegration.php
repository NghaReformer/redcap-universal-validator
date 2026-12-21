<?php
namespace INSPIRE\UniversalValidator;

/** Project adapter; pure resolution/evaluation remains in the temporal components. */
trait TemporalIntegration
{
    /** @var array per-request memo: pid => temporalOptions() (PRF-3) */
    private $temporalOptionsMemo=[];
    /**
     * Read once per rule build, not once per tag: the parse asks for these
     * options on every tagged field, and a 1,000-tag project read the setting
     * 1,751 times per page view (PRF-3). getRules() and validateSettings() pass
     * $fresh, so each rule build starts from the stored value.
     */
    private function temporalOptions($pid=null,$fresh=false)
    {
        $key=(string)($pid===null?'':$pid);
        if(!$fresh && isset($this->temporalOptionsMemo[$key])) return $this->temporalOptionsMemo[$key];
        return $this->temporalOptionsMemo[$key]=['qualified'=>in_array($this->getProjectSetting('enable-event-instance-refs',$pid),[true,1,'1','true'],true),
            // arithmetic in the condition keys that take it (ModeRegistry::condOptions)
            'arith'=>in_array($this->getProjectSetting('enable-condition-arithmetic',$pid),[true,1,'1','true'],true)];
    }
    private function temporalActivationProblems($pid)
    {
        $dd=$this->dataDictionary($pid);
        if (!$dd) return ['Event/instance preflight could not read project metadata.'];
        $shape=TemporalMetadata::load($pid,$dd);
        if (!$shape->events()) return ['Event/instance preflight could not read event metadata.'];
        $errors=[];$perField=[];
        foreach ($dd as $field=>$meta) {
            // null for a field with no module tag, which is most fields: PHP 8 warned on each.
            // with arithmetic: whether the project allows it is the rule build's check
            foreach (AnnotationRules::parseAllTags($meta['field_annotation'] ?? '', ['qualified'=>true,'arith'=>true]) ?: [] as $rule) {
                $perField[$field][]=$rule;
                if (!TemporalRules::extended($rule)) continue;
                foreach (array_merge(TemporalRules::validate($rule),TemporalRules::validateProject($rule,$shape)) as $error) $errors[]=$field.': '.$error;
                foreach (TemporalRules::fields($rule) as $source) if (!isset($dd[$source])) $errors[]=$field.': unknown source field '.$source.'.';
            }
        }
        // Grouped as the rule build groups them (AnnotationRules::groupMulti), so a field the
        // form accepts is not refused here, nor the other way round (wargame 2026-12-03, D1).
        foreach (Branching::fieldConflicts(AnnotationRules::groupMulti($perField)) as $field=>$conflict) $errors[]=Branching::message($field,$conflict);
        return array_values(array_unique($errors));
    }
    private function temporalScanStructure($pid, array $rules)
    {
        foreach ($rules as $rule) if (TemporalRules::extended($rule)) {
            $digest=TemporalMetadata::load($pid,$this->dataDictionary($pid) ?: [],$unread)->digest();
            // A digest of events that could not be read is not the project's (R5-4).
            if ($unread) $this->noteConfigUnread($pid,'the project\'s events');
            return ['dialect'=>TemporalRules::VERSION, 'enabled'=>$this->temporalOptions($pid)['qualified'],
                'project'=>$digest];
        }
        return [];
    }
    private function temporalReadFields(array $rules,$pid)
    {
        $fields=[];$dd=$this->dataDictionary($pid)?:[];
        foreach($rules as $r)foreach(TemporalRules::fields($r) as $f){$fields[$f]=true;if(isset($dd[$f]['form_name']))$fields[$dd[$f]['form_name'].'_complete']=true;}
        // Dictionary order starts with this project's primary key, even in cron
        // where REDCap's ambient current project may be different.
        if($dd){$pk=array_key_first($dd);if(is_string($pk))$fields[$pk]=true;}
        return array_keys($fields);
    }
    private function temporalReadRecord($pid,$record,array $rules,?ProjectShape $shape=null,$event=null)
    {
        if($record===null||$record==='')return [];
        // A form nobody opened reads blank, not '0': its status field is how the
        // resolver tells an entry from a row other forms made (wargame C2). No rule
        // can read a status value (ScanRuns::scanPlan(), R3G-3).
        $request=['project_id'=>$pid,'return_format'=>'array','records'=>[$record],'fields'=>$this->temporalReadFields($rules,$pid),
            'returnBlankForGrayFormStatus'=>true];
        if($shape && $event!==null){
            $events=[];$known=true;
            foreach($rules as $rule){$needed=TemporalRules::eventIds($rule,$shape,$event);if($needed===null){$known=false;break;}foreach($needed as $id)$events[$id]=true;}
            if($known && $events)$request['events']=array_keys($events);
        }
        $data=\REDCap::getData($request);
        if(!is_array($data)||($data&&!isset($data[$record]))||isset($data[$record])&&!is_array($data[$record]))throw new \RuntimeException('Extended reference data unavailable.');
        return $data[$record]??[];
    }
    private function temporalContext(array $ctx,$form,$unsaved=false)
    {
        return ['event'=>$ctx['event_id'],'instrument'=>$form,'instance'=>$ctx['instance'],'values'=>$ctx['values'],'unsaved'=>$unsaved];
    }
    private function temporalPrepared(array $rule,ProjectShape $shape,array $node,array $ctx,$browser=false,$mayRead=null)
    {
        $resolver=$this->temporalResolverFor($shape,$node,$browser);
        if(isset($rule['branches'])){
            $out=$rule;$problems=[];$active=[];$fallback=null;$selectorUnknown=false;$selectorStale=false;$selectorWhy=[];
            // A mode with branch groups (@UVRANGE: one per reference) picks one branch per group (Branching).
            // A selector that cannot be resolved, or was read when the page was built, belongs to its own
            // group then: the other groups are still judged (UniversalValidator::ruleFindings, QRID_activeVariants).
            $groupMode=ModeRegistry::modeOfType($rule['type']??'');
            $groupKey=ModeRegistry::branchGroup($groupMode);$group=[];$picks=[];$unknownGroup=[];$staleGroup=[];$offGroup=[];
            foreach($rule['branches'] as $i=>$branch)$group[$i]=Branching::groupOf($branch,$groupKey);
            $grouped=count(array_unique($group))>1;
            $groupName=ModeRegistry::branchGroupName($groupMode)?:'group';
            $label=function($g)use($groupName){return $g===''?'the limits without a '.$groupName:$groupName.' "'.$g.'"';};
            foreach($rule['branches'] as $i=>$branch){
                $flat=array_merge($rule,$branch);unset($flat['branches']);
                // The selector alone: a test or an operand that cannot be resolved belongs to its branch, not to the choice of branch.
                $gate=$flat;foreach(ModeRegistry::condKeys('test') as $k)unset($gate[$k]);foreach(ModeRegistry::operandKeys() as $rk)unset($gate[$rk['key']]);
                $g=TemporalRules::compile($gate,$resolver,$shape,$ctx,$browser,$mayRead);
                if($browser){
                    $b=$this->temporalPrepared($flat,$shape,$node,$ctx,true,$mayRead);
                    if($b['problems']){
                        $b['rule']['deferred']=true;$b['rule']['deferredWhy']=[TemporalRules::pageWhy($b['problems'])];
                        unset($b['rule']['references'],$b['rule']['uniqueRecordAsts']);
                        // Keep the successfully compiled selector so an inactive
                        // unresolved assertion does not poison another branch.
                        if(isset($g['rule']['whenAst']))$b['rule']['whenAst']=$g['rule']['whenAst'];
                    }
                    $out['branches'][$i]=$b['rule'];
                    if($b['problems']||!empty($b['offPage'])||TemporalRules::extended($flat))$offGroup[$group[$i]]=true;
                    if($g['problems']){$selectorUnknown=true;$unknownGroup[$group[$i]]=true;$selectorWhy[$group[$i]]=array_merge($selectorWhy[$group[$i]]??[],$g['problems']);}
                    if(!empty($g['stale'])){$selectorStale=true;$staleGroup[$group[$i]]=true;}
                }else{
                    if(empty($branch['when'])){$fallback=$i;if(!isset($picks[$group[$i]]))$picks[$group[$i]]=['else'=>$i,'active'=>[]];else $picks[$group[$i]]['else']=$i;}
                    elseif($g['problems']){$selectorUnknown=true;$unknownGroup[$group[$i]]=true;}
                    elseif(($g['rule']['when']??'')==='1=1'){$active[]=$i;$picks[$group[$i]]['active'][]=$i;}
                }
            }
            // A selector withheld from this viewer alone: the audit reads every form and does choose a branch,
            // so the page says that the rule is checked after the save, as it does for a rule without branches (CHOICES-7).
            $withheldOnly=function(array $why){return $why&&array_values(array_unique($why))===['unauthorized'];};
            if($selectorUnknown&&(!$grouped||count($unknownGroup)===count(array_unique($group)))){
                if(!$browser||!$withheldOnly(array_merge(...array_values($selectorWhy))))return ['rule'=>$out,'problems'=>['unresolved branch selector']];
                $out['deferredChecked']=true;
                return ['rule'=>$out,'problems'=>['unauthorized']];
            }
            if($browser){
                // A selector read when the page was built may pick the wrong branch, so no
                // branch blocks: not even a "notFuture" that reads only the live field.
                // Otherwise each branch carries its own snapshot marks (compile), and a
                // branch whose "from" is on this page blocks as the rule says.
                if($grouped){
                    // Per group: a selector that cannot be resolved defers its own group (the page names it,
                    // selectorBlocked), and a stale one makes only its own group advisory.
                    foreach($out['branches'] as $i=>$_){
                        if(isset($unknownGroup[$group[$i]])){
                            $out['branches'][$i]['deferred']=true;$out['branches'][$i]['selectorBlocked']=true;
                            // The page names the reference on this line (QRIDRangeInit).
                            $alone=$withheldOnly($selectorWhy[$group[$i]]??[]);
                            $out['branches'][$i]['deferredWhy']=[TemporalRules::pageWhy([$alone?'unauthorized':'unresolved branch selector'])];
                            if($alone)$out['branches'][$i]['deferredChecked']=true;
                        }
                        if(isset($staleGroup[$group[$i]])){
                            $out['branches'][$i]['blockSave']='off';$out['branches'][$i]['snapshotGate']=true;
                            if(empty($out['branches'][$i]['snapshotFields']))$out['branches'][$i]['snapshotFields']=['saved event/instance values'];
                        }
                        // compile makes every branch of an event/instance rule advisory. A group that names no
                        // other event or instance and reads nothing off this page is judged as any rule on this
                        // page is, and blocks as it says; one that names one never blocks, even where that is
                        // this entry, as a rule alone does.
                        if(!isset($offGroup[$group[$i]])&&!isset($unknownGroup[$group[$i]])&&!isset($staleGroup[$group[$i]])){
                            unset($out['branches'][$i]['extendedAdvisory']);
                            $own=array_merge($rule,$rule['branches'][$i]);
                            if(isset($own['blockSave']))$out['branches'][$i]['blockSave']=$own['blockSave'];else unset($out['branches'][$i]['blockSave']);
                        }
                    }
                }elseif($selectorStale){
                    // Branches do not inherit rule-level keys on the page, so each carries the mark its note reads.
                    foreach($out['branches'] as $i=>$_){$out['branches'][$i]['blockSave']='off';$out['branches'][$i]['snapshotGate']=true;
                        if(empty($out['branches'][$i]['snapshotFields']))$out['branches'][$i]['snapshotFields']=['saved event/instance values'];}
                    $out['snapshotFields']=['saved event/instance values'];
                }
                $out['blockSave']='off';return ['rule'=>$out,'problems'=>[]];}
            if($grouped){
                // Each group's pick, prepared on its own, travels as an else branch of that group under its own
                // index, so ruleFindings evaluates every group and names the branch that judged each finding.
                // "_groups" keeps the rule's group count, which decides whether findings carry their group.
                // A group that cannot be prepared is named in groupProblems, and the other groups go on.
                $flatOut=['type'=>$rule['type']??'single','fields'=>$rule['fields'],'branches'=>[],'_groups'=>count(array_unique($group))];
                // groupKeep: the groups not judged here, whose returned fields keep what they hold (ruleFindings).
                $groupProblems=[];$groupKeep=array_map('strval',array_keys($unknownGroup));
                foreach(array_keys($unknownGroup) as $gk)$groupProblems[]=$label($gk).': unresolved branch selector';
                foreach($picks as $gk=>$p){
                    if(isset($unknownGroup[$gk]))continue;
                    if(count($p['active'])>1)return ['rule'=>$out,'problems'=>['multiple active branches']];
                    $pick=$p['active']?$p['active'][0]:($p['else']??null);
                    if($pick===null)continue;
                    $flat=array_merge($rule,$rule['branches'][$pick]);unset($flat['branches']);
                    $res=$this->temporalPrepared($flat,$shape,$node,$ctx,false,null);
                    if($res['problems']){$groupProblems[]=$label($gk).': '.implode(', ',$res['problems']);$groupKeep[]=(string)$gk;continue;}
                    $b=$res['rule'];unset($b['type'],$b['fields']);if(($b['when']??null)!=='1=0')unset($b['when']);
                    $flatOut['branches'][$pick]=$b;
                }
                // Every group named a problem: no part of the field is judged, so the problems are the
                // rule's, as when every selector is unresolved.
                if($groupProblems&&count($groupProblems)===count(array_unique($group)))return ['rule'=>$out,'problems'=>[implode('; ',$groupProblems)]];
                if(!$flatOut['branches']){unset($out['branches']);$out['when']='1=0';return ['rule'=>$out,'problems'=>[],'groupProblems'=>$groupProblems,'groupKeep'=>$groupKeep];}
                return ['rule'=>$flatOut,'problems'=>[],'groupProblems'=>$groupProblems,'groupKeep'=>$groupKeep];
            }
            if(count($active)>1)return ['rule'=>$out,'problems'=>['multiple active branches']];
            $pick=$active?$active[0]:$fallback;
            if($pick===null){unset($out['branches']);$out['when']='1=0';return ['rule'=>$out,'problems'=>[]];}
            $flat=array_merge($rule,$rule['branches'][$pick]);unset($flat['branches']);
            // The chosen branch travels with the flattened rule, so a finding can
            // name the branch that judged it (ScanDimensions keeps one per branch).
            $res=$this->temporalPrepared($flat,$shape,$node,$ctx,false,null);$res['branch']=$pick;
            return $res;
        }
        $prepared=TemporalRules::compile($rule,$resolver,$shape,$ctx,$browser,$mayRead);
        if(!$browser && !$prepared['problems'] && ($prepared['rule']['when']??null)==='1=0')return $prepared;
        if(($rule['uniqueScope']??null)==='record'&&!$prepared['problems']){
            $tests=[];
            if ($browser && $mayRead) foreach (TemporalRules::fields($rule) as $requiredField) {
                if (!$mayRead($requiredField)) return ['rule'=>$rule,'problems'=>['unauthorized']];
            }
            $results=[];
            // Values compare as @UVEXISTS compares them (Logic::lookupKey): letter case
            // ignored unless caseSensitive, numbers by value in a field that holds them.
            $fold=empty($rule['caseSensitive']);
            // "max": an entry is refused once max OTHER entries of the record hold its tuple.
            $max=isset($rule['uniqueMax'])?max(1,(int)$rule['uniqueMax']):1;
            foreach($rule['fields'] as $field){
                $meta=$shape->field($field);if(!$meta||$meta['form']!==$ctx['instrument'])continue;
                $parts=array_merge([$field],$rule['uniqueWith']??[]);$current=[];$currentOps=[];$marks=$this->lookupMarks($this->temporalPid,$parts);
                foreach($parts as $f){$v=$resolver->resolve(['ref',$f,null],$ctx);if($v['state']!=='ok')return ['rule'=>$rule,'problems'=>[$v['state']]];$current[$f]=$v['value'];$currentOps[$f]=($browser&&!empty($v['self']))?['ref',$f,null]:['lit',$v['value']];}
                $index=$this->temporalUniqueTuples($resolver,$node,$meta['form'],$field,$parts,$fold,$marks);
                if($index['problem']!==null)return ['rule'=>$rule,'problems'=>[$index['problem']]];
                $own=$ctx['event'].'|'.$ctx['instance'];
                if(!$browser){
                    // Saved data: is this entry's tuple held by any OTHER entry? One lookup.
                    $holders=$index['holders'][self::temporalTupleKey($current,$parts,$fold,$marks)]??[];
                    unset($holders[$own]);$results[$field]=count($holders)<$max;continue;
                }
                // The page compares a live date in the form REDCap stores it (read.logicValue
                // turns 31-12-2026 into 2026-12-31), so the other entries go as saved.
                $clauses=[];$sent=[];
                foreach($index['tuples'] as $id=>$tuple){
                    if((string)$id===$own)continue;
                    // Entries holding the same tuple are one clause: the page asks "is my value taken", not "by how many".
                    $key=self::temporalTupleKey($tuple,$parts,$fold,$marks);if(isset($sent[$key]))continue;$sent[$key]=true;
                    // Under "max" only a tuple already held by max other entries refuses this one.
                    if($max>1){$others=$index['holders'][$key]??[];unset($others[$own]);if(count($others)<$max)continue;}
                    $eq=[];foreach($parts as $f)$eq[]=['cmp',TemporalLogic::sameOp($fold,$marks[$f]),$currentOps[$f],['lit',$tuple[$f]]];$clauses[]=['not',['and',$eq]];
                }
                $tests[$field]=['and',$clauses];
            }
            $prepared['rule']['message']=$rule['message']??($max>1?'This value is already held by '.$max.' other events or repeats in this record.':'This value duplicates another event or repeat in this record.');
            if($browser){
                $prepared['rule']['uniqueRecordAsts']=[];
                foreach($tests as $field=>$tree)$prepared['rule']['uniqueRecordAsts'][$field]=['temporal',$tree];
                $prepared['rule']['snapshotFields']=['other entries in this record'];
                $prepared['offPage']=true;
            }else{
                $prepared['rule']['uniqueRecordResults']=$results;
            }
            // The tuple comparison carries its own flags in its operator ("same:FOLD:MARK"),
            // in both engines, so the page gate keeps the rule's caseSensitive for its "when"
            // as authored: forcing it on made the page read [site]='a' exactly while the
            // audit folded case, so a rule the server enforced never ran in the browser.
        }
        return $prepared;
    }
    private $temporalPid=null;
    private $temporalBudget=null;
    private $arithBudget=null;
    private $temporalResolver=null;
    private $temporalUniqueIndex=[];
    private $temporalShapes=[];

    /** One record (or page) evaluation: a fresh budget, and nothing remembered from the last record. */
    private function temporalBegin($pid)
    {
        $this->temporalPid=$pid;$this->temporalBudget=new ReferenceBudget();$this->arithBudget=new ReferenceBudget();
        $this->temporalResolver=null;$this->temporalUniqueIndex=[];
    }

    /**
     * The record's evaluation budget as a charge for Logic::evaluate: arithmetic
     * on long numbers pays before it is worked out, as @UVDELTA does. The extended
     * audit and the scan start the budget per record; a save with no event or
     * instance rule has not, and starts it here (findingsDelta does the same).
     * Arithmetic has a budget of its own, so long products spend nothing of the
     * record's event and instance reads (RT-S3).
     */
    private function evaluationCharge($pid)
    {
        if($this->arithBudget===null)$this->temporalBegin($pid);
        $budget=$this->arithBudget;
        return function($units)use($budget){return $budget->take($units);};
    }

    /**
     * What a rule problem says of a condition $key whose arithmetic was not
     * worked out (Logic::evaluate's $limited). $subject names the condition
     * when "the "$key" condition" does not, as for a branch.
     */
    private static function arithLimitWhy($key, $subject = null)
    {
        return ($subject !== null ? $subject : 'the "'.$key.'" condition').' was not worked out: a number in its arithmetic is longer than '.ExactDecimal::MAX_DIGITS
            .' digits, or the evaluation budget for this record is spent';
    }

    /**
     * Project metadata, once per request. A durable scan used to rebuild it for
     * EVERY record. Only a complete answer is kept, as dataDictionary() does, so
     * a transient metadata failure stays retryable.
     */
    private function temporalShape($pid,?array $dd=null)
    {
        $key=(string)$pid;
        if(isset($this->temporalShapes[$key]))return $this->temporalShapes[$key];
        $shape=TemporalMetadata::load($pid,$dd??($this->dataDictionary($pid)?:[]));
        $complete=$shape->fieldsKnown()&&$shape->events();
        foreach($shape->events() as $event)if(!is_array($event['forms']??null)||!is_bool($event['eventRepeats']??null)||!isset($event['arm'],$event['order']))$complete=false;
        if($complete)$this->temporalShapes[$key]=$shape;
        return $shape;
    }

    /** One resolver per record, so saved collections are read once rather than once per host context. */
    private function temporalResolverFor(ProjectShape $shape,array $node,$browser)
    {
        $held=$this->temporalResolver;
        if($held===null||$held['shape']!==$shape||$held['budget']!==$this->temporalBudget||$held['browser']!==(bool)$browser||$held['node']!==$node){
            $resolver=new AddressResolver($shape,$node,10000,$this->temporalBudget);
            if($browser)$resolver->chargePageBytes();else $resolver->shareAcrossContexts();
            // A Missing Data Code was not entered: a walk back to the nearest value steps over it (DLT-1).
            if($this->temporalPid!==null)$resolver->notEntered($this->missingDataCodes($this->temporalPid));
            $this->temporalUniqueIndex=[];
            $held=$this->temporalResolver=['shape'=>$shape,'budget'=>$this->temporalBudget,'browser'=>(bool)$browser,'node'=>$node,'resolver'=>$resolver];
        }
        return $held['resolver'];
    }

    /** Components compare as TemporalLogic's "same:FOLD:MARK" does: by Logic::lookupKey. */
    private static function temporalTupleKey(array $tuple,array $parts,$fold,array $marks)
    {
        $key=[];foreach($parts as $f)$key[]=Logic::lookupKey($tuple[$f]??'',$fold,$marks[$f]??null);
        return serialize($key);   // binary-safe, unlike json_encode on a value that is not UTF-8
    }

    /**
     * Every saved entry's uniqueness tuple on one instrument, read ONCE per
     * record. Each host context used to re-read every other entry, which is
     * quadratic: a record stopped being checkable at about 220 repeat instances
     * because the rescans alone spent the evaluation budget.
     * tuples: "event|instance" => [field => value] (entries whose own value is
     * blank, or a Missing Data Code, are left out: neither is ever a
     * duplicate). holders: tuple key => the entries holding it.
     */
    private function temporalUniqueTuples(AddressResolver $resolver,array $node,$form,$field,array $parts,$fold,array $marks)
    {
        $cacheKey=$form.'|'.implode(',',$parts).'|'.($fold?'fold':'exact');
        if(isset($this->temporalUniqueIndex[$cacheKey]))return $this->temporalUniqueIndex[$cacheKey];
        $index=['problem'=>null,'tuples'=>[],'holders'=>[]];$count=0;$codes=$this->missingDataCodes($this->temporalPid);
        foreach($this->hostContextsFor(self::recordContexts($node),$form,$this->temporalPid) as $other){
            if(++$count>10000){$index['problem']='limit';break;}
            $oc=$this->temporalContext($other,$form);$tuple=[];
            foreach($parts as $f){$v=$resolver->resolve(['ref',$f,null],$oc);if($v['state']!=='ok'){$index['problem']=$v['state'];break 2;}$tuple[$f]=$v['value'];}
            if($tuple[$field]===''||($codes&&self::isMissingCode($tuple[$field],$codes)))continue;
            $id=$other['event_id'].'|'.$other['instance'];
            $index['tuples'][$id]=$tuple;$index['holders'][self::temporalTupleKey($tuple,$parts,$fold,$marks)][$id]=true;
        }
        return $this->temporalUniqueIndex[$cacheKey]=$index;
    }

    private function foldTemporalRules(array $rules,$pid,$record,$instrument,$event,$instance,$context)
    {
        $this->temporalPid=$pid;$extended=[];$legacy=[];
        foreach($rules as $i=>$r){if(empty($r['configError'])&&TemporalRules::extended($r))$extended[$i]=$r;else $legacy[$i]=$r;}
        // with the fields windowSavedValues() reads next for this page, so they come in one read (WIN-9)
        $out=$this->foldRuleConditions($legacy,$pid,$record,$instrument,$event,$instance,$context,self::windowTodayFields($rules));
        if(!$extended)return $out;
        $this->temporalBegin($pid);
        try{
            $dd=$this->dataDictionary($pid)?:[];$shape=$this->temporalShape($pid,$dd);$node=$this->temporalReadRecord($pid,$record,$extended,$shape,$event);
            // The two exceptions of a page without an event reference (foldRuleConditions) hold here too: the
            // fields the project shares, and on a survey the fields whose answer may be told.
            $mayRead=$this->fieldReader($pid,$context);$named=[];
            foreach($extended as $r)foreach(TemporalRules::fields($r) as $f)$named[$f]=$f;
            $ctx=['event'=>$event,'instrument'=>$instrument,'instance'=>$instance,'unsaved'=>true,'values'=>[],
                'answerable'=>$this->answerableFields($pid,$context,array_values($named),$instrument)];
            $bucket=$shape->bucket($event,$instrument);
            if($bucket['state']==='ok') $ctx['values']=$bucket['bucket']===null?($node[$event]??[]):($node['repeat_instances'][$event][$bucket['bucket']][$instance]??[]);
            foreach($extended as $i=>$r){
                // Do not ship complete record-local uniqueness tuples unless every component is disclosable.
                $p=$this->temporalPrepared($r,$shape,$node,$ctx,true,$mayRead);$out[$i]=$p['rule'];
                if($p['problems']){$out[$i]['deferred']=true;$out[$i]['deferredWhy']=[TemporalRules::pageWhy($p['problems'])];
                    // Every folded key the browser could act on: condition trees, record tuples, operands.
                    $folded=['whenAst','uniqueRecordAsts','references'];foreach(ModeRegistry::refKeys('cond','test') as $rk)$folded[]=$rk['ast'];foreach(ModeRegistry::operandKeys() as $rk){$folded[]=$rk['op'];if(isset($rk['nearest']['found']))$folded[]=$rk['nearest']['found'];}
                    foreach($folded as $k)unset($out[$i][$k]);
                    if(isset($out[$i]['branches']))foreach($out[$i]['branches'] as &$b){$b['deferred']=true;if(!empty($out[$i]['deferredChecked']))$b['deferredChecked']=true;foreach($folded as $k)unset($b[$k]);}unset($b);
                }
            }
        }catch(\Throwable $e){foreach($extended as $i=>$r){$out[$i]=['type'=>$r['type'],'fields'=>$r['fields'],'deferred'=>true,'deferredWhy'=>['Extended source data unavailable.'],'blockSave'=>'off'];}}
        ksort($out);return array_values($out);
    }

    /** $only: the indexes of the rules this pass audits (null = all); $rules as a whole decides the fields claimed twice. */
    /**
     * Whether a rule hosted in the entry $context can read the entry being saved
     * ($event, $instance), from the references it reads other entries by
     * ($reads, TemporalRules::crossReads()). A reference lands on one event from
     * each host (ProjectShape::eventId()); one that walks back to the nearest
     * value reads the entries its walk passes (AddressResolver::walkReads()).
     * A save of visit 3 cannot change what visit 2 compares with, and with a
     * value at every visit a save of visit 1 changes visit 2 alone, so the other
     * entries are not judged again. Whatever cannot be said queues the entry, as
     * before.
     */
    private function entryReadsSaved(array $reads,AddressResolver $resolver,ProjectShape $shape,array $context,$event,$instance)
    {
        foreach($reads as $read){
            $ref=$read['ref'];
            if($read['walks']){
                // null: this reference does not walk, and lands on one event as any other does
                $walk=$resolver->walkReads($ref,$context,$event,$instance);
                if($walk===true)return true;
                if($walk===false)continue;
            }
            $meta=$shape->field($ref[1]);
            if(!$meta||empty($meta['form']))return true;
            $at=$shape->eventId($ref[3]??null,$context['event'],$meta['form']);
            if(($at['state']??null)==='absent')continue;
            if(($at['state']??null)!=='ok'||(string)$at['event']===(string)$event)return true;
        }
        return false;
    }
    /** Whether every one of $fields is blank in $values (a missing field counts as blank). */
    private static function entryBlank(array $fields,array $values)
    {
        foreach($fields as $f)if(isset($values[$f])&&(is_array($values[$f])||!Logic::isBlank((string)$values[$f])))return false;
        return true;
    }
    private function auditTemporalRules(array $rules,$pid,$record,$instrument,$event,$instance,$logMode,?array $only=null)
    {
        $extended=[];$dd=$this->dataDictionary($pid)?:[];$only=$only===null?null:array_fill_keys($only,true);
        foreach($rules as $i=>$r){if(!empty($r['configError'])||!TemporalRules::extended($r)||($only!==null&&!isset($only[$i])))continue;
            // No saved instrument: a required rule is left to the scan, as in auditPhase (REQ-10).
            if($instrument===null&&ModeRegistry::modeOfType((string)($r['type']??''))==='required')continue;
            // A field the rule only searches ("also") does not re-check it when saved.
            foreach(TemporalRules::fields($r,false) as $f)if($instrument===null||($dd[$f]['form_name']??null)===$instrument){$extended[$i]=$r;break;}}
        if(!$extended)return;
        $this->temporalBegin($pid);
        try {$node=$this->temporalReadRecord($pid,$record,$extended);$shape=$this->temporalShape($pid,$dd);$all=self::recordContexts($node);
            if (!$all) throw new \RuntimeException('No readable host contexts.');
        } catch (\Throwable $e) {
            foreach ($extended as $i=>$rule) $this->logUnconfigurable($i,$rule['fields'],'Extended audit incomplete: source data unavailable; run the validation scan.',$instrument,$event,$instance);
            return;
        }
        // The limit counts entries (a form at one event and instance), not rule and entry
        // pairs: 40 tagged fields on a 13-visit record are 13 entries, not 520 (review DLT-3).
        $limit=(int)$this->getProjectSetting('qualified-audit-max-contexts',$pid);if($limit<1)$limit=500;$entries=[];
        $dupes=array_fill_keys(self::duplicateFields($rules),true);
        $stopped=false;
        // The entry being saved is judged first, for every rule, and another host context
        // only where the save can change its verdict (wargame P4). In record order the
        // context limit stopped before the saved entry of a long repeat, and every save
        // re-logged every other entry's violation. A rule that reads the saved instrument
        // across entries (TemporalRules::crossFields()) may change anywhere; one that reads
        // it only in its own row changes only where that row is the saved one. Of the
        // entries elsewhere, only one whose rule can read the saved entry is queued
        // (entryReadsSaved, review DLT-3).
        $saved=[];$row=(int)($instance?:1);
        foreach($extended as $i=>$rule)foreach($this->ruleHostForms($rule,$pid)['forms'] as $form=>$fields)foreach($this->hostContextsFor($all,$form,$pid) as $ctx){
            if($form===$instrument&&(string)$ctx['event_id']===(string)$event&&(int)$ctx['instance']===$row)$saved[]=[$i,$rule,$form,$fields,$ctx];
        }
        $named=[];
        $judge=function(array $list)use(&$stopped,&$named,&$entries,$limit,$event,$instance,$shape,$node,$dupes,$logMode,$pid,$record){
            foreach($list as list($i,$rule,$form,$fields,$ctx)){
                // Once the audit stops, every rule and host it did not finish is named once.
                // Returning after the first notice left the later rules unchecked AND unmentioned.
                if($stopped){if(!isset($named[$i.'|'.$form])){$named[$i.'|'.$form]=true;$this->logUnconfigurable($i,$fields,'Extended audit incomplete: context limit or evaluation budget reached; run the validation scan.',$form,$event,$instance);}continue;}
                if($this->temporalBudget->exhausted()){$named[$i.'|'.$form]=true;$this->logUnconfigurable($i,$fields,'Extended audit incomplete: context limit or evaluation budget reached; run the validation scan.',$form,$ctx['event_id'],$ctx['instance']);$stopped=true;continue;}
                // An entry past the limit is left to the scan and named once per rule; the entries
                // already counted are still judged for the rules that follow.
                $entry=$form.'|'.$ctx['event_id'].'|'.$ctx['instance'];
                if(!isset($entries[$entry])){
                    if(count($entries)>=$limit){if(!isset($named[$i.'|'.$form])){$named[$i.'|'.$form]=true;$this->logUnconfigurable($i,$fields,'Extended audit incomplete: context limit or evaluation budget reached; run the validation scan.',$form,$ctx['event_id'],$ctx['instance']);}continue;}
                    $entries[$entry]=true;
                }
                $prepared=$this->temporalPrepared($rule,$shape,$node,$this->temporalContext($ctx,$form));
                if($prepared['problems']){
                    // Only "absent": the entry the rule reads does not exist here (no visit before the
                    // first, no instance before instance 1, an entry not saved yet). That is the record,
                    // not the rule's configuration, so no such notice is written for it (wargame C8).
                    if(in_array('absent',$prepared['problems'],true)&&!array_diff($prepared['problems'],['absent','unresolved']))continue;
                    $this->logUnconfigurable($i,$fields,'Extended validation unavailable: '.implode(', ',$prepared['problems']),$form,$ctx['event_id'],$ctx['instance']);continue;
                }
                // One branch group's problem: logged, and the rest of the field is still judged.
                if(!empty($prepared['groupProblems']))$this->logUnconfigurable($i,$fields,'Extended validation unavailable for part of this field: '.implode('; ',$prepared['groupProblems']),$form,$ctx['event_id'],$ctx['instance']);
                // The prepared rule carries only the branches picked here: the rule as written says
                // which fields it returns to, so a branch not picked empties its own (ruleFindings).
                $this->auditRule($prepared['rule'],$i,$ctx['values'],$dupes,array_fill_keys($fields,true),$logMode,$pid,$record,$form,$ctx['event_id'],$ctx['instance'],
                    null,[],['returnOwner'=>$rule,'returnKeep'=>$prepared['groupKeep']??[]]);
            }
        };
        // The saved entry is judged before anything is spent on choosing the others (DELTA-1):
        // on a long record that choice used up the budget, and the saved entry went unjudged.
        $judge($saved);
        $rest=[];
        $resolver=$instrument===null?null:$this->temporalResolverFor($shape,$node,false);
        foreach($extended as $i=>$rule){
            $everywhere=$instrument===null;
            $reads=$instrument===null?null:TemporalRules::crossReads($rule);
            $blankInert=ModeRegistry::blankInert((string)($rule['type']??''));
            foreach(TemporalRules::crossFields($rule) as $f)if(!isset($dd[$f]['form_name'])||$dd[$f]['form_name']===$instrument)$everywhere=true;
            foreach($this->ruleHostForms($rule,$pid)['forms'] as $form=>$fields)foreach($this->hostContextsFor($all,$form,$pid) as $ctx){
                $here=(string)$ctx['event_id']===(string)$event&&(int)$ctx['instance']===$row;
                if($here&&$form===$instrument)continue;
                // An entry whose fields are all blank cannot change for a rule that finds nothing in blanks
                // (ModeRegistry::blankInert): 998 blank instances between two values used up the context limit.
                if($blankInert&&!$here&&self::entryBlank($fields,$ctx['values']))continue;
                if($here||($everywhere&&($reads===null||$this->entryReadsSaved($reads,$resolver,$shape,$this->temporalContext($ctx,$form),$event,$row))))$rest[]=[$i,$rule,$form,$fields,$ctx];
            }
        }
        $judge($rest);
    }
}
