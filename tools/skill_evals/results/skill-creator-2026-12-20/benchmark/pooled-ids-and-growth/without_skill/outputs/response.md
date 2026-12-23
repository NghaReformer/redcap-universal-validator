I've written the annotations for both fields in **annotations.md**. Please check one thing first: I didn't have the Universal REDCap Validation Toolkit documentation, so the `@UV-...` tag names and parameter spellings are my best guess. Under every tag block there is a plain-language rule table that is exact, so if a tag is spelled differently in your module version, keep the rule and change the spelling. Test on a dev copy before production.

**pool_ids**: the save is blocked unless the box holds exactly 4 valid, different specimen IDs.
- IDs can be separated by spaces, tabs, line breaks, commas or semicolons, so a scanner that adds Enter after each scan still works.
- Each ID must match `ST` + one digit + `-` + 5 digits + a check character, in capitals.
- The check character is ISO 7064 Mod 37,36 computed over the ID **without the dash** (`ST1-003590` → `ST100359` → `0`). I worked this out from your example: all four of your example IDs pass with this convention, and none of them pass with the alternatives I tried.
- I added a block on **duplicate IDs** in one pool, since a repeated ID means fewer than 4 specimens.
- The file includes a short reference implementation and 10 test cases with their results, so you can check the module behaves the same way.

**weight_kg / wfa_z**
- `wfa_z` is read-only. The module fills it using the WHO 2006 weight-for-age LMS method, by age in days (0 to 1856), with WHO's adjustment for scores beyond ±3. It stays empty, never 0, when it can't be computed.
- Outside −2 to 2 you get a warning. Outside −5 to 5 the save is blocked unless `weight_reason` has a real reason (at least 5 non-space characters, so "." or "ok" won't unlock it). Exactly ±2 and ±5 count as inside.
- `weight_reason` only appears when it's needed, through branching logic.

**Choices I made for safety (tell me if you want any changed):**
1. **I didn't type the WHO LMS coefficients from memory.** One wrong value would quietly give wrong z-scores for a whole age band. Load them from the official WHO expanded tables, or confirm the module's built-in copy against WHO Anthro on a few real children.
2. **Weights that can't be z-scored still get checked.** This covers missing sex, date of birth or visit date, or a child aged 5 or older. A hard 0.5 to 40 kg range catches impossible values and unit mistakes, plus a warning that says why there is no z-score. Without this, a weight entered before the date of birth would skip every check.
3. **A visit date before the date of birth blocks the save.**
4. **An empty pool_ids box isn't blocked by the validator.** Mark the field Required instead, so a form can still be saved partway through.
5. **Lowercase IDs are rejected, not auto-corrected,** so what's stored is exactly what was validated.

**Two things to confirm:**
- Does the module have a WHO z-score function? If not, plain REDCap can't do the table lookup at save time, and we'd need a different design, for example computing it in your export pipeline and using Data Quality rules.
- Do you want a check that a specimen ID isn't already used in **another** pool? That needs a cross-record rule, so I left it out for now.
