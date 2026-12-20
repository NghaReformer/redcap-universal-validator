---
tags: [skill-creator]
max_turns: 30
timeout_seconds: 900
allowed_tools: [Read, Glob, Grep, Skill, Write, Edit, Bash]
---

Two fields in our pooled TB testing study need validation, please write the annotations into annotations.md.

pool_ids is a Notes field where lab techs scan the 4 specimen IDs of one pool, e.g. "ST1-003590 ST2-10442S ST3-20001J ST1-00412P". Each ID is ST, a digit, a dash, 5 digits and an ISO 7064 Mod 37,36 check character. Block the save if any ID is wrong or there aren't exactly 4.

weight_kg is for children under 5. sex is 1=male 2=female, dob and visit_date exist on the same form, and wfa_z is an empty read-only field for the weight-for-age z-score. Warn outside -2 to 2, block outside -5 to 5 unless staff write a reason in weight_reason.
