The annotations for both fields are in `annotations.md`. I checked each one with the module's own rule engine (version 2.6.2).

**uv_lint:** OK, 0 refused. **uv_expect:** 32 of 32 tests passed. Neither field needs the arithmetic setting or event/instance references.

**`pool_ids`**
```text
@UVREQUIRED={"blockSave":"hard"} @UVALIDATE={"type":"pooled","algorithm":"3736","pattern":"ST[0-9]-[0-9]{5}[0-9A-Z]","idLengths":[10],"expectedIds":4,"blockSave":"hard"}
```
The save is held unless the box contains exactly 4 valid IDs. That covers a wrong check character, 3 or 5 IDs, the same tube scanned twice, stray text and an empty box. Your example `ST1-003590 ST2-10442S ST3-20001J ST1-00412P` passes. IDs can be separated by spaces, commas or line breaks.

**`weight_kg`**
```text
@UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-2,2],"softBlock":"off","hard":[-5,5],"hardBlock":"hard","return":{"z":"[wfa_z]"}} @UVJUSTIFY={"reason":"[weight_reason]"}
```
This uses the WHO 2006 weight-for-age z-score and writes it into `wfa_z`.
- **Outside −2 to 2:** a warning only. The save goes through without a question.
- **Outside −5 to 5:** the save is held until staff write a reason in `weight_reason`.

For a 12-month-old boy:
- 7.7 kg (z −2.05) gets a warning.
- 5.2 kg (z −5.12) is held.
- 96 kg typed instead of 9.6 (z 63.86) is held.

**Choices I made without asking (easy to change):**
- **Blank `pool_ids` holds the save.** You asked for exactly 4 IDs, so I added `@UVREQUIRED`. Remove it if techs need to save a pool before scanning.
- **The site digit can be 0–9.** That's how you described it. If there's no site 0, use `ST[1-9]`.
- **The dash is required.** An ID scanned without it (`ST1003590`) is refused. Tell me if any labels print without the dash.
- **"Warn" means a message only.** It doesn't ask "Save anyway?". This matters because in a sick-child clinic many weights fall below −2.
- **`weight_reason` is assumed to exist.** It needs to be a Text or Notes field on the same form as `weight_kg`, not read-only or hidden. If it doesn't exist yet, it needs adding as a Notes field, "Reason the weight is outside the usual range", on the weight form. I haven't added it.
- **Module version 2.6.2 is assumed.** Check the module folder name on your server (`universal_validator_vX.Y.Z`). If it's a different version, tell me and I'll recheck.

**Before you add these:**
- **The weight isn't checked in some cases:** when `sex`, `dob` or `visit_date` is blank, when sex isn't 1 or 2, or when the child is 5 or older. `annotations.md` suggests three optional tags for those fields. They only ask "Save anyway?" and are also tested.
- **Keep REDCap's number validation on `weight_kg`.** A reason lets any value past the hard limit.
- **Blocking only works on the form.** API and Data Import Tool writes aren't stopped. The post-save audit logs them, and the Validation scan finds them.
- **If the project already has records,** run the Validation scan for `pool_ids` and `weight_kg` first. Otherwise any saved record that breaks a rule will be held the next time someone saves its form.

I haven't changed anything in REDCap. Try these in a development project first. I'll only upload to a project if you expressly ask me to, for that project.
