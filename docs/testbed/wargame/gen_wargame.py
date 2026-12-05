"""Build the REDCap project XML files of the @UVJUSTIFY / @UVCOUNTER wargame.

Writes three files next to this script, each uploaded on REDCap's New Project
page ("Upload a REDCap project XML file"):

    uvwg_justify.xml   project WJ (longitudinal, repeating form, two surveys)
    uvwg_counter.xml   project WC (two arms, repeating form and event, survey)
    uvwg_lookup.xml    project WL (classic, one form; 55,000 records are
                       imported afterwards, see seed_lookup_csv())

The format follows what REDCap 17.0.6 exports (export_project_odm.php with
surveys). Data Access Groups are added on the DAG page after the upload. The
run sheet is ../JUSTIFY_COUNTER_WARGAME.md.

    python gen_wargame.py            write the three XML files
    python gen_wargame.py --b64      also print each file gzip+base64, to
                                     paste into the browser pane
"""
import base64
import gzip
import os
import sys
from xml.sax.saxutils import quoteattr, escape

HERE = os.path.dirname(os.path.abspath(__file__))

YN = [("1", "Yes"), ("0", "No")]

SURVEY_ATTRS = (
    'instructions="" offline_instructions="" acknowledgement="" stop_action_acknowledgement="" '
    'stop_action_delete_response="0" question_by_section="{qbs}" display_page_number="0" '
    'question_auto_numbering="0" survey_enabled="1" save_and_return="{sar}" save_and_return_code_bypass="0" '
    'logo="" hide_title="0" view_results="0" min_responses_view_results="10" check_diversity_view_results="0" '
    'end_survey_redirect_url="" survey_expiration="" promis_skip_question="0" survey_auth_enabled_single="0" '
    'edit_completed_response="0" hide_back_button="0" show_required_field_text="1" confirmation_email_subject="" '
    'confirmation_email_content="" confirmation_email_from="" confirmation_email_from_display="" '
    'confirmation_email_attach_pdf="0" confirmation_email_attachment="" text_to_speech="0" '
    'text_to_speech_language="en" end_survey_redirect_next_survey="0" '
    'end_survey_redirect_redcap_share_before_next_survey="0" end_survey_redirect_next_survey_logic="" theme="" '
    'text_size="1" font_family="16" custom_css="" theme_text_buttons="" theme_bg_page="" theme_text_title="" '
    'theme_bg_title="" theme_text_sectionheader="" theme_bg_sectionheader="" theme_text_question="" '
    'theme_bg_question="" enhanced_choices="0" repeat_survey_enabled="0" repeat_survey_btn_text="" '
    'repeat_survey_btn_location="BEFORE_SUBMIT" response_limit="" response_limit_include_partials="1" '
    'response_limit_custom_text="" survey_time_limit_days="" survey_time_limit_hours="" '
    'survey_time_limit_minutes="" email_participant_field="" end_of_survey_pdf_download="0" pdf_save_to_field="" '
    'pdf_save_to_event_id="" pdf_save_translated="0" pdf_auto_archive="0" pdf_econsent_version="" '
    'pdf_econsent_type="" pdf_econsent_firstname_field="" pdf_econsent_firstname_event_id="" '
    'pdf_econsent_lastname_field="" pdf_econsent_lastname_event_id="" pdf_econsent_dob_field="" '
    'pdf_econsent_dob_event_id="" pdf_econsent_allow_edit="0" pdf_econsent_signature_field1="" '
    'pdf_econsent_signature_field2="" pdf_econsent_signature_field3="" pdf_econsent_signature_field4="" '
    'pdf_econsent_signature_field5="" survey_width_percent="" survey_show_font_resize="1" '
    'survey_btn_text_prev_page="" survey_btn_text_next_page="" survey_btn_text_submit="" '
    'survey_btn_hide_submit="0" survey_btn_hide_submit_logic=""'
)

VALIDATION = {  # field validation -> (TextValidationType, DataType)
    None: (None, "text"),
    "int": ("int", "integer"),
    "float": ("float", "float"),
    "date_ymd": ("date_ymd", "date"),
}


def F(name, form, ftype, label, annot="", choices=None, val=None, sec=None, branch=None, calc=None, ident=False, note=None):
    return dict(name=name, form=form, type=ftype, label=label, annot=annot, choices=choices, val=val,
                sec=sec, branch=branch, calc=calc, ident=ident, note=note)


def rng(lo, hi, extra=""):
    return '@UVRANGE={"hard":[%s,%s]%s}' % (lo, hi, extra)


def jus(reason, extra=""):
    return '@UVJUSTIFY={"reason":"[%s]"%s}' % (reason, extra)


# --------------------------------------------------------------------------
# Project WJ: @UVJUSTIFY
# --------------------------------------------------------------------------
def wj_fields():
    e, m, r, sp, sf, b = "wj_enrol", "wj_main", "wj_rep", "wj_svy_paged", "wj_svy_flat", "wj_bad"
    out = [
        F("record_id", e, "text", "Record ID"),
        F("we_name", e, "text", "Participant name (test data)"),

        F("jm_wt", m, "text", "Weight (kg)", rng(30, 250, ',"unit":"kg"') + " " + jus("jm_wt_why"), val="float", sec="Range and reason"),
        F("jm_wt_why", m, "text", "Why this weight"),
        F("jm_bw", m, "text", "Birth weight (kg)", '@UVRANGE={"soft":[2.5,4.5],"hard":[0.5,6],"unit":"kg"} ' + jus("jm_bw_why"), val="float"),
        F("jm_bw_why", m, "select", "Why this birth weight", choices=[("1", "Re-measured"), ("2", "Clinician confirmed"), ("3", "Other")]),

        F("jm_max", m, "text", "Maximum dose (mg)", val="int", sec="Assertions"),
        F("jm_dose", m, "text", "Dose (mg)", '@UVASSERT={"assert":"[jm_dose]<=[jm_max]","blockSave":"hard"} ' + jus("jm_dose_why"), val="int"),
        F("jm_dose_why", m, "textarea", "Why this dose"),
        F("jm_score_a", m, "text", "Score A", val="int"),
        F("jm_score_b", m, "text", "Score B", '@UVASSERT={"assert":"[jm_score_a] + [jm_score_b] <= 20","blockSave":"hard"} ' + jus("jm_total_why"), val="int"),
        F("jm_total_why", m, "radio", "Why the total is right", choices=[("1", "Scores checked"), ("2", "Scored by a second rater")]),

        F("jm_wt0", m, "text", "Screening weight (kg)", val="float", sec="Change from a reference"),
        F("jm_wt1", m, "text", "Weight now (kg)", '@UVDELTA={"vs":"[jm_wt0]","max":5,"unit":"kg","blockSave":"confirm"} ' + jus("jm_delta_why"), val="float"),
        F("jm_delta_why", m, "text", "Why the weights differ"),
        F("jm_wt_prev", m, "text", "Visit weight (kg)", '@UVDELTA={"vs":"previous-event","max":5,"unit":"kg","blockSave":"hard"} ' + jus("jm_prev_why"), val="float"),
        F("jm_prev_why", m, "text", "Why the visit weight changed"),

        # @UVEXISTS warns only by default; WJ-17 needs a hold for the reason to release.
        # The 2026-12-03 run on pid 158 still had "@UVEXISTS=record" (warn only).
        F("jm_mother", m, "text", "Mother's record ID",
          '@UVEXISTS={"in":"record","blockSave":"hard"} ' + jus("jm_mother_why"), sec="Lookups"),
        F("jm_mother_why", m, "text", "Why the mother has no record"),
        F("jm_uid", m, "text", "Participant code",
          '@UVALIDATE={"algorithm":"none","pattern":"WG-[0-9]{3}","blockSave":"hard"} @UVUNIQUE={"blockSave":"hard"} ' + jus("jm_uid_why")),
        F("jm_uid_why", m, "text", "Why the code is right"),

        F("jm_sys", m, "text", "Systolic pressure (mmHg)", rng(70, 200) + " " + jus("jm_bp_why"), val="int", sec="One reason for two fields"),
        F("jm_dia", m, "text", "Diastolic pressure (mmHg)", rng(40, 130) + " " + jus("jm_bp_why"), val="int"),
        F("jm_bp_why", m, "text", "Why the pressures are right"),

        F("jm_wo", m, "text", "Enrolment weight (kg)", "@UVWRITEONCE " + rng(30, 250) + " " + jus("jm_wo_why"), val="float", sec="Edges"),
        F("jm_wo_why", m, "text", "Why the enrolment weight is right"),
        # @UVRANGE refuses "blockSave" (it takes softBlock / hardBlock), so the
        # warn-only rule is an @UVASSERT, as it was fixed on pid 158.
        F("jm_off", m, "text", "Oxygen saturation (%)",
          '@UVASSERT={"assert":"[jm_off]>=90","blockSave":"off","message":"Below 90%: check the probe."} '
          + jus("jm_off_why"), val="int"),
        F("jm_off_why", m, "text", "Why the saturation is right"),
        F("jm_temp", m, "text", "Temperature (C)", rng(34, 42) + " " + jus("jm_temp_why"), val="float"),
        F("jm_temp_why", m, "text", "Why the temperature is right (10 characters or more)",
          '@UVALIDATE={"algorithm":"none","pattern":".{10,}","blockSave":"hard"}'),
        F("jm_hr_show", m, "radio", "Explain the heart rate?", choices=YN),
        F("jm_hr", m, "text", "Heart rate (bpm)", rng(30, 220) + " " + jus("jm_hr_why"), val="int"),
        F("jm_hr_why", m, "text", "Why the heart rate is right", branch="[jm_hr_show]='1'"),
        F("jm_xss", m, "text", "Label test value", rng(0, 10) + " " + jus("jm_xss_why"), val="int"),
        F("jm_xss_why", m, "text", 'Why $& $$ <i>x</i> "q"'),
        F("jm_mlm", m, "text", "Language test value",
          rng(0, 10) + " " + jus("jm_mlm_why", ',"message":{"en":"Say why this value is right (EN).","fr":"Dites pourquoi cette valeur est juste (FR)."}'), val="int"),
        F("jm_mlm_why", m, "text", "Why the language test value is right"),

        F("jr_wt", r, "text", "Kit weight (kg)", rng(30, 250) + " " + jus("jr_wt_why"), val="float"),
        F("jr_wt_why", r, "text", "Why this kit weight"),

        F("js_wt", sp, "text", "Weight (kg)", rng(30, 250) + " " + jus("js_wt_why"), val="float", sec="Page one"),
        F("js_wt_why", sp, "text", "Why this weight"),
        F("js_far", sp, "text", "Hours fasted", rng(0, 24) + " " + jus("js_far_why"), val="int", sec="Page two"),
        F("js_far_why", sp, "text", "Why the fasting time is right", sec="Page three"),

        F("jf_wt", sf, "text", "Weight (kg)", rng(30, 250) + " " + jus("jf_wt_why"), val="float", sec="Part one"),
        F("jf_req", sf, "text", "Required answer", "@UVREQUIRED " + jus("jf_req_why")),
        F("jf_wt_why", sf, "text", "Why this weight", sec="Part two"),
        F("jf_req_why", sf, "text", "Why the answer is blank"),
    ]
    # refused configurations: each wb_X carries a range and names wb_X_why
    bad = [
        ("def", "text", '@DEFAULT="n/a"', None),
        ("ro", "text", "@READONLY", None),
        ("hid", "text", "@HIDDEN-SURVEY", None),
        ("hpdf", "text", "@HIDDEN-PDF", None),
        ("ct", "text", "@CALCTEXT(if([wb_ct]>10,'x',''))", None),
        ("rt", "textarea", "@RICHTEXT", None),
        ("wo", "text", "@UVWRITEONCE", None),
        ("calc", "calc", "", None),
        ("cb", "checkbox", "", [("1", "One"), ("2", "Two")]),
        ("yn", "yesno", "", None),
        ("ph", "text", "@PLACEHOLDER='not @DEFAULT'", None),
    ]
    out.append(F("wb_intro", b, "descriptive", "Each field below must show a configuration error, except wb_hpdf.", sec="Refused reason fields"))
    for key, ftype, annot, choices in bad:
        out.append(F("wb_" + key, b, "text", "Value %s" % key, rng(0, 10) + " " + jus("wb_%s_why" % key), val="int"))
        f = F("wb_%s_why" % key, b, ftype, "Reason %s" % key, annot, choices=choices)
        if ftype == "calc":
            f["calc"] = "[wb_calc]*2"
        out.append(f)
    out += [
        F("wb_rid", b, "text", "Value rid", rng(0, 10) + " " + jus("record_id"), val="int"),
        F("wb_oth", b, "text", "Value oth", rng(0, 10) + " " + jus("we_name"), val="int"),
        F("wb_self", b, "text", "Value self", rng(0, 10) + " " + jus("wb_self"), val="int"),
        # Two byte-identical tags: reproduces defect D1 of the 2026-12-03 run (the
        # form merges them, the event/instance preflight refuses them). While D1
        # stands, drop the second tag before turning event references on (WJ-16).
        F("wb_twice", b, "text", "Value twice", rng(0, 10) + " " + jus("wb_twice_why") + " " + jus("wb_twice_why"), val="int"),
        F("wb_twice_why", b, "text", "Reason twice"),
        F("wb_none", b, "text", "Value none", jus("wb_none_why"), val="int"),
        F("wb_none_why", b, "text", "Reason none"),
        F("wb_short", b, "text", "Value short", rng(0, 10) + " @UVJUSTIFY=[wb_short_why]", val="int"),
        F("wb_short_why", b, "text", "Reason short"),
        F("wb_when", b, "text", "Value when", rng(0, 10) + ' @UVJUSTIFY={"reason":"[wb_when_why]","when":"[wb_when]>1"}', val="int"),
        F("wb_when_why", b, "text", "Reason when"),
        F("wb_bs", b, "text", "Value blockSave", rng(0, 10) + ' @UVJUSTIFY={"reason":"[wb_bs_why]","blockSave":"off"}', val="int"),
        F("wb_bs_why", b, "text", "Reason blockSave"),
        F("wb_ev", b, "text", "Value event", rng(0, 10) + ' @UVJUSTIFY={"reason":"[visit_a_arm_1][wb_ev_why]"}', val="int"),
        F("wb_ev_why", b, "text", "Reason event"),
    ]
    return out


WJ = dict(
    name="UV WARGAME JUSTIFY 2.5.0", oid="UVWARGAMEJUSTIFY",
    missing="UNK, Unknown\nNA, Not applicable",
    arms=[(1, "Arm 1", [("visit_a_arm_1", "Visit A"), ("visit_b_arm_1", "Visit B")])],
    designations={
        "visit_a_arm_1": ["wj_enrol", "wj_main", "wj_rep", "wj_svy_paged", "wj_svy_flat", "wj_bad"],
        "visit_b_arm_1": ["wj_main"],
    },
    repeating_forms={"visit_a_arm_1": ["wj_rep"]},
    repeating_events=[],
    surveys={"wj_svy_paged": dict(qbs=1, sar=0), "wj_svy_flat": dict(qbs=0, sar=0)},
    fields=wj_fields,
)


# --------------------------------------------------------------------------
# Project WC: @UVCOUNTER
# --------------------------------------------------------------------------
def cnt(opts=None):
    return "@UVCOUNTER" if opts is None else "@UVCOUNTER=" + opts


def wc_fields():
    s, c, v, k, u, sv, b = "wc_screen", "wc_consent", "wc_visit", "wc_kit", "wc_unsched", "wc_svy", "wc_bad"
    E = "[eligible]='1'"
    out = [
        F("record_id", s, "text", "Record ID"),
        F("eligible", s, "radio", "Eligible?", choices=YN, sec="Screening"),
        F("consent", s, "radio", "Consented?", choices=YN),
        F("sex", s, "radio", "Sex", choices=[("1", "Male"), ("2", "Female")]),
        F("age_group", s, "select", "Age group", choices=[("1", "Child"), ("2", "Adult")]),
        F("national_id", s, "text", "National ID (text)"),
        F("nid_num", s, "text", "National number", val="int"),
        F("clinic", s, "text", "Clinic"),
        F("score_a", s, "text", "Score A", val="int"),
        F("score_b", s, "text", "Score B", val="int"),
        F("score_c", s, "text", "Score C", val="int"),

        F("c_all", s, "text", "Screening number (every record)", cnt(), sec="Counters"),
        F("c_elig", s, "text", "Enrolment number", cnt('{"when":"%s and [consent]=\'1\'"}' % E)),
        F("c_dag", s, "text", "Site enrolment ID", cnt('{"when":"%s","scope":"dag","format":"{dag}-{seq:4}"}' % E)),
        F("c_user", s, "text", "Number per user", cnt('{"when":"%s","scope":"user"}' % E)),
        F("c_with", s, "text", "Number per sex and age group", cnt('{"when":"%s","with":["sex","age_group"]}' % E)),
        F("c_key", s, "text", "Person number (repeat same)", cnt('{"when":"%s","key":["national_id"]}' % E)),
        F("c_key_num", s, "text", "Person number by national number", cnt('{"when":"%s","key":["nid_num"]}' % E)),
        F("c_key_none", s, "text", "Person number (repeat none)", cnt('{"when":"%s","key":["national_id"],"repeat":"none"}' % E)),
        F("c_key_strat", s, "text", "Person number per site", cnt('{"when":"%s","key":["national_id"],"scope":"dag","distinct":"stratum"}' % E)),
        F("c_case", s, "text", "Person number, case counts", cnt('{"when":"%s","key":["national_id"],"caseSensitive":true}' % E)),
        F("c_arith", s, "text", "Number when scores add to 12", cnt('{"when":"[score_a] + [score_b] + [score_c] >= 12","scope":"dag"}')),
        F("c_from", s, "text", "Register number", cnt('{"when":"%s","from":501,"format":"S-{seq:4}"}' % E)),
        F("c_wide", s, "text", "Wide number", cnt('{"from":998,"format":"X{seq:3}"}')),
        F("c_arm", s, "text", "Number per arm", cnt('{"when":"%s","scope":"arm"}' % E)),
        F("c_samp", s, "text", "Sampling order per site", cnt('{"when":"%s","scope":"dag"}' % E), val="int"),
        F("c_chain", s, "text", "Number after the sampling order", cnt('{"when":"[c_samp] <> \'\'"}')),
        F("c_rng", s, "text", "Counter with a range", cnt() + " " + rng(1, 3), val="int"),
        F("c_pre", s, "text", "Field that gets a counter later"),

        F("samp_pick", c, "calc", "Picked for consent (every 5th)", calc="if(mod([c_samp],5)=0,1,0)"),
        # @UVREQUIRED inherits the page's blockSave "off"; WC-49 needs a hold.
        F("samp_consent", c, "text", "Consent date", "@UVREQUIRED={\"when\":\"[samp_pick]='1'\",\"blockSave\":\"hard\"}", val="date_ymd"),

        F("attended", v, "radio", "Attended?", choices=YN),
        F("v_each", v, "text", "Visit number (one count)", cnt('{"when":"[attended]=\'1\'","each":"event"}')),
        F("v_each_scope", v, "text", "Visit number (count per event)", cnt('{"when":"[attended]=\'1\'","each":"event","scope":"event"}')),

        F("kit_lot", k, "text", "Kit lot"),
        F("k_no", k, "text", "Kit number", cnt('{"each":"instance","format":"K{seq:5}"}')),
        F("k_bad", k, "text", "Kit counter with the default each (refused)", cnt()),

        F("u_reason", u, "text", "Reason for the unscheduled visit"),
        F("u_inst", u, "text", "Unscheduled visit number", cnt('{"each":"instance"}')),
        F("u_bad", u, "text", "Unscheduled counter per event (refused)", cnt('{"each":"event"}')),

        F("sv_elig", sv, "radio", "Are you eligible?", choices=YN, sec="Page one"),
        F("sv_nid", sv, "text", "Your national ID", ident=True),
        F("sv_no", sv, "text", "Survey number", cnt('{"when":"[sv_elig]=\'1\'"}'), sec="Page two"),
        F("sv_user", sv, "text", "Survey number per user", cnt('{"when":"[sv_elig]=\'1\'","scope":"user"}')),
        F("sv_key", sv, "text", "Survey number by ID (refused)", cnt('{"key":["sv_nid"]}')),
        F("sv_note", sv, "text", "Anything else?"),
    ]
    bad = [
        ("short", "text", None, "@UVCOUNTER=dag"),
        ("select", "text", None, cnt('{"when":"%s","select":{"every":5}}' % E)),
        ("bs", "text", None, cnt('{"blockSave":"hard"}')),
        ("twice", "text", None, cnt('{"when":"%s","when":"[consent]=\'1\'"}' % E)),
        ("ev", "text", None, cnt('{"when":"[screen_arm_1][eligible]=\'1\'"}')),
        ("amp", "text", None, cnt('{"when":"%s && [consent]=\'1\'"}' % E)),
        ("scope", "text", None, cnt('{"scope":"site"}')),
        ("projdag", "text", None, cnt('{"scope":["project","dag"]}')),
        ("scev", "text", None, cnt('{"when":"%s","scope":"event"}' % E)),
        ("keystr", "text", None, cnt('{"key":"national_id"}')),
        ("keydag", "text", None, cnt('{"when":"%s","key":["national_id"],"scope":"dag"}' % E)),
        ("from", "text", None, cnt('{"from":"501"}')),
        ("fmt", "text", None, cnt('{"format":"S-{n:04}"}')),
        ("fmt13", "text", None, cnt('{"format":"S{seq:13}"}')),
        ("fmt2", "text", None, cnt('{"format":"S{seq}-{seq}"}')),
        ("date", "text", "date_ymd", cnt()),
        ("notes", "textarea", None, cnt()),
        ("own", "text", None, cnt('{"when":"[kb_own]<>\'\'"}')),
        ("cbwith", "text", None, cnt('{"with":["kb_cb"]}')),
        ("loop_a", "text", None, cnt('{"when":"[kb_loop_b]<>\'\'"}')),
        ("loop_b", "text", None, cnt('{"when":"[kb_loop_a]<>\'\'"}')),
        ("cnt", "text", None, cnt()),
    ]
    first = True
    for key, ftype, val, annot in bad:
        out.append(F("kb_" + key, b, ftype, "Counter %s" % key, annot, val=val,
                     sec="Refused counters (every field shows an error except kb_cnt)" if first else None))
        first = False
    out.append(F("kb_cb", b, "checkbox", "A checkbox", choices=[("1", "A"), ("2", "B")]))
    out.append(F("kb_radio", b, "radio", "Counter on a radio", cnt(), choices=YN))
    out.append(F("kb_jus", b, "text", "A reason naming a counter (refused)", rng(0, 1) + " " + jus("kb_cnt"), val="int"))
    return out


WC = dict(
    name="UV WARGAME COUNTER 2.5.0", oid="UVWARGAMECOUNTER",
    missing="UNK, Unknown",
    arms=[(1, "Arm 1", [("screen_arm_1", "Screen"), ("visit_1_arm_1", "Visit 1"), ("visit_2_arm_1", "Visit 2"), ("unsched_arm_1", "Unsched")]),
          (2, "Arm 2", [("screen_arm_2", "Screen"), ("visit_1_arm_2", "Visit 1")])],
    designations={
        "screen_arm_1": ["wc_screen", "wc_consent", "wc_svy", "wc_bad"],
        "visit_1_arm_1": ["wc_visit", "wc_kit"],
        "visit_2_arm_1": ["wc_visit"],
        "unsched_arm_1": ["wc_unsched"],
        "screen_arm_2": ["wc_screen"],
        "visit_1_arm_2": ["wc_visit"],
    },
    repeating_forms={"visit_1_arm_1": ["wc_kit"]},
    repeating_events=["unsched_arm_1"],
    surveys={"wc_svy": dict(qbs=1, sar=1)},
    fields=wc_fields,
)


# --------------------------------------------------------------------------
# Project WL: lookups on a large project
# --------------------------------------------------------------------------
def wl_fields():
    m = "wl_main"
    return [
        F("record_id", m, "text", "Record ID"),
        F("wl_code", m, "text", "Code (unique, 55,000 values)", '@UVUNIQUE={"blockSave":"hard"}'),
        F("wl_half", m, "text", "Half code (unique, 30,000 values)", "@UVUNIQUE"),
        F("wl_ref", m, "text", "A code that must exist", '@UVEXISTS={"in":"[wl_code]"}'),
        F("wl_b1", m, "text", "Lookup field 4", "@UVUNIQUE", sec="More lookup fields"),
        F("wl_b2", m, "text", "Lookup field 5", "@UVUNIQUE"),
        F("wl_b3", m, "text", "Lookup field 6", '@UVEXISTS={"in":"[wl_half]"}'),
    ]


WL = dict(name="UV WARGAME LOOKUP 2.5.0", oid="UVWARGAMELOOKUP", missing="", arms=None,
          designations=None, repeating_forms={}, repeating_events=[], surveys={}, fields=wl_fields)


def seed_lookup_csv(first, last, half=30000):
    """Rows first..last of WL's seed: record_id,wl_code,wl_half."""
    lines = ["record_id,wl_code,wl_half"]
    for i in range(first, last + 1):
        lines.append("%d,C%06d,%s" % (i, i, ("H%06d" % i) if i <= half else ""))
    return "\n".join(lines) + "\n"


# --------------------------------------------------------------------------
# XML writer
# --------------------------------------------------------------------------
def form_label(form):
    return form.replace("_", " ").title()


def build(p):
    fields = p["fields"]()
    forms = []
    for f in fields:
        if f["form"] not in forms:
            forms.append(f["form"])
    longitudinal = p["arms"] is not None
    a = []
    w = a.append
    w('<?xml version="1.0" encoding="UTF-8" ?>')
    w('<ODM xmlns="http://www.cdisc.org/ns/odm/v1.3" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" '
      'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:redcap="https://projectredcap.org" '
      'xsi:schemaLocation="http://www.cdisc.org/ns/odm/v1.3 schema/odm/ODM1-3-1.xsd" ODMVersion="1.3.1" '
      'FileOID="000-00-0000" FileType="Snapshot" Description=%s AsOfDateTime="2026-12-03T12:00:00" '
      'CreationDateTime="2026-12-03T12:00:00" SourceSystem="REDCap" SourceSystemVersion="17.0.6">' % quoteattr(p["name"]))
    w('<Study OID="Project.%s">' % p["oid"])
    w('<GlobalVariables>')
    w('\t<StudyName>%s</StudyName>' % escape(p["name"]))
    w('\t<StudyDescription>%s</StudyDescription>' % escape("Wargame test project for the Universal REDCap Validation Toolkit 2.5.0. Delete after the run."))
    w('\t<ProtocolName>%s</ProtocolName>' % escape(p["name"]))
    for tag, val in [("RecordAutonumberingEnabled", "0"), ("CustomRecordLabel", ""), ("SecondaryUniqueField", ""),
                     ("SecondaryUniqueFieldDisplayValue", "0"), ("SecondaryUniqueFieldDisplayLabel", "0"),
                     ("SchedulingEnabled", "0"), ("SurveysEnabled", "1" if p["surveys"] else "0"),
                     ("SurveyInvitationEmailField", ""), ("SurveyParticipantIdentifiers", "0"),
                     ("RandomizationEnabled", "0"), ("DisplayTodayNowButton", "1"), ("PreventBranchingEraseValues", "0"),
                     ("RequireChangeReason", "0"), ("DataHistoryPopup", "1"), ("OrderRecordsByField", ""),
                     ("taskCompleteStatus", "2"), ("DataResolutionWorkflowEnabled", "0"),
                     ("FieldCommentLogOptionEditDelete", "1"), ("DataResolutionWorkflowHideClosedQueries", "0"),
                     ("MyCapEnabled", "0"), ("Purpose", "0"), ("PurposeOther", ""), ("ProjectNotes", "")]:
        w('\t<redcap:%s>%s</redcap:%s>' % (tag, escape(val), tag))
    w('\t<redcap:MissingDataCodes>%s</redcap:MissingDataCodes>' % escape(p["missing"]).replace("\n", "&#10;"))
    if p["repeating_forms"] or p["repeating_events"]:
        w('\t<redcap:RepeatingInstrumentsAndEvents>')
        for ev in p["repeating_events"]:
            w('\t\t<redcap:RepeatingEvent redcap:UniqueEventName="%s"/>' % ev)
        for ev, fl in p["repeating_forms"].items():
            w('\t\t<redcap:RepeatingInstruments>')
            for fm in fl:
                w('\t\t\t<redcap:RepeatingInstrument redcap:UniqueEventName="%s" redcap:RepeatInstrument="%s" redcap:CustomLabel=""/>' % (ev, fm))
            w('\t\t</redcap:RepeatingInstruments>')
        w('\t</redcap:RepeatingInstrumentsAndEvents>')
    if p["surveys"]:
        w('\t<redcap:SurveysGroup>')
        for fm, s in p["surveys"].items():
            w('\t\t<redcap:Surveys form_name="%s" title=%s %s/>' % (fm, quoteattr(form_label(fm)), SURVEY_ATTRS.format(**s)))
        w('\t</redcap:SurveysGroup>')
    w('</GlobalVariables>')
    w('<MetaDataVersion OID="Metadata.%s_2026-12-03_1200" Name=%s redcap:RecordIdField="record_id">' % (p["oid"], quoteattr(p["name"])))
    if longitudinal:
        events = [(ev, label, num, arm) for num, arm, evs in p["arms"] for ev, label in evs]
        w('\t<Protocol>')
        for i, (ev, _, _, _) in enumerate(events, 1):
            w('\t\t<StudyEventRef StudyEventOID="Event.%s" OrderNumber="%d" Mandatory="No"/>' % (ev, i))
        w('\t</Protocol>')
        for i, (ev, label, num, arm) in enumerate(events, 1):
            rep = "Yes" if ev in p["repeating_events"] else "No"
            w('\t<StudyEventDef OID="Event.%s" Name=%s Type="%s" Repeating="%s" redcap:EventName=%s redcap:CustomEventLabel="" '
              'redcap:UniqueEventName="%s" redcap:ArmNum="%d" redcap:ArmName=%s redcap:DayOffset="%d" redcap:OffsetMin="0" redcap:OffsetMax="0">'
              % (ev, quoteattr("%s (%s)" % (label, arm)), "Common", rep, quoteattr(label), ev, num, quoteattr(arm), i))
            for j, fm in enumerate(p["designations"][ev], 1):
                w('\t\t<FormRef FormOID="Form.%s" OrderNumber="%d" Mandatory="No" redcap:FormName="%s"/>' % (fm, j, fm))
            w('\t</StudyEventDef>')
    # forms and item groups: a new group at the first field and at each section header
    groups = {}   # form -> [(group_oid, [fields])]
    for f in fields:
        g = groups.setdefault(f["form"], [])
        if not g or f["sec"]:
            g.append(("%s.%s" % (f["form"], f["name"]), []))
        g[-1][1].append(f)
    for fm in forms:
        repeating = any(fm in fl for fl in p["repeating_forms"].values())
        w('\t<FormDef OID="Form.%s" Name=%s Repeating="%s" redcap:FormName="%s">' % (fm, quoteattr(form_label(fm)), "Yes" if repeating else "No", fm))
        for goid, _ in groups[fm]:
            w('\t\t<ItemGroupRef ItemGroupOID="%s" Mandatory="No"/>' % goid)
        w('\t\t<ItemGroupRef ItemGroupOID="%s.%s_complete" Mandatory="No"/>' % (fm, fm))
        w('\t</FormDef>')
    for fm in forms:
        for goid, gf in groups[fm]:
            w('\t<ItemGroupDef OID="%s" Name=%s Repeating="No">' % (goid, quoteattr(form_label(fm))))
            for f in gf:
                for oid in item_oids(f):
                    w('\t\t<ItemRef ItemOID="%s" Mandatory="No" redcap:Variable="%s"/>' % (oid, f["name"]))
            w('\t</ItemGroupDef>')
        w('\t<ItemGroupDef OID="%s.%s_complete" Name="Form Status" Repeating="No">' % (fm, fm))
        w('\t\t<ItemRef ItemOID="%s_complete" Mandatory="No" redcap:Variable="%s_complete"/>' % (fm, fm))
        w('\t</ItemGroupDef>')
    codelists = []
    for fm in forms:
        for f in [x for x in fields if x["form"] == fm]:
            for line in item_defs(f, codelists):
                w(line)
        cf = F("%s_complete" % fm, fm, "select", "Complete?", choices=[("0", "Incomplete"), ("1", "Unverified"), ("2", "Complete")], sec="Form Status")
        for line in item_defs(cf, codelists):
            w(line)
    for line in codelists:
        w(line)
    w('</MetaDataVersion>')
    w('</Study>')
    w('</ODM>')
    return "\n".join(a) + "\n"


def item_oids(f):
    if f["type"] == "checkbox":
        return ["%s___%s" % (f["name"], c) for c, _ in f["choices"]]
    return [f["name"]]


def item_defs(f, codelists):
    out = []
    t = f["type"]
    tv, dt = VALIDATION[f["val"]]
    common = ""
    if f["note"]:
        common += " redcap:FieldNote=%s" % quoteattr(f["note"])
    if f["sec"]:
        common += " redcap:SectionHeader=%s" % quoteattr(f["sec"])
    if f["branch"]:
        common += " redcap:BranchingLogic=%s" % quoteattr(f["branch"])
    if f["ident"]:
        common += ' redcap:Identifier="y"'
    if f["annot"]:
        common += " redcap:FieldAnnotation=%s" % quoteattr(f["annot"])
    q = "\t\t<Question><TranslatedText>%s</TranslatedText></Question>" % escape(f["label"])
    n = f["name"]
    if t == "checkbox":
        raw = " | ".join("%s, %s" % (c, l) for c, l in f["choices"])
        for c, _ in f["choices"]:
            oid = "%s___%s" % (n, c)
            out.append('\t<ItemDef OID="%s" Name="%s" DataType="boolean" Length="1" redcap:Variable="%s" redcap:FieldType="checkbox"%s>' % (oid, oid, n, common))
            out += [q, '\t\t<CodeListRef CodeListOID="%s.choices"/>' % oid, "\t</ItemDef>"]
            codelists += ['\t<CodeList OID="%s.choices" Name="%s" DataType="boolean" redcap:Variable="%s" redcap:CheckboxChoices=%s>' % (oid, oid, n, quoteattr(raw)),
                          '\t\t<CodeListItem CodedValue="1"><Decode><TranslatedText>Checked</TranslatedText></Decode></CodeListItem>',
                          '\t\t<CodeListItem CodedValue="0"><Decode><TranslatedText>Unchecked</TranslatedText></Decode></CodeListItem>',
                          '\t</CodeList>']
        return out
    if t in ("radio", "select", "yesno"):
        choices = f["choices"] or YN
        length = max(len(c) for c, _ in choices)
        dtype = "boolean" if t == "yesno" else "text"
        out.append('\t<ItemDef OID="%s" Name="%s" DataType="%s" Length="%d" redcap:Variable="%s" redcap:FieldType="%s"%s>' % (n, n, dtype, length, n, t, common))
        out += [q, '\t\t<CodeListRef CodeListOID="%s.choices"/>' % n, "\t</ItemDef>"]
        codelists.append('\t<CodeList OID="%s.choices" Name="%s" DataType="%s" redcap:Variable="%s">' % (n, n, dtype, n))
        for c, l in choices:
            codelists.append('\t\t<CodeListItem CodedValue="%s"><Decode><TranslatedText>%s</TranslatedText></Decode></CodeListItem>' % (c, escape(l)))
        codelists.append('\t</CodeList>')
        return out
    if t == "calc":
        out.append('\t<ItemDef OID="%s" Name="%s" DataType="float" Length="999" redcap:Variable="%s" redcap:FieldType="calc" redcap:Calculation=%s%s>'
                   % (n, n, n, quoteattr(f["calc"] or ""), common))
        return out + [q, "\t</ItemDef>"]
    vt = ' redcap:TextValidationType="%s"' % tv if tv else ""
    out.append('\t<ItemDef OID="%s" Name="%s" DataType="%s" Length="999" redcap:Variable="%s" redcap:FieldType="%s"%s%s>' % (n, n, dt, n, t, vt, common))
    return out + [q, "\t</ItemDef>"]


def main():
    for fname, p in [("uvwg_justify.xml", WJ), ("uvwg_counter.xml", WC), ("uvwg_lookup.xml", WL)]:
        xml = build(p)
        path = os.path.join(HERE, fname)
        with open(path, "w", encoding="utf-8", newline="\n") as fh:
            fh.write(xml)
        print("%s %d bytes, %d fields" % (fname, len(xml.encode("utf-8")), len(p["fields"]())))
        if "--b64" in sys.argv:
            print(base64.b64encode(gzip.compress(xml.encode("utf-8"), 9)).decode("ascii"))


if __name__ == "__main__":
    main()
