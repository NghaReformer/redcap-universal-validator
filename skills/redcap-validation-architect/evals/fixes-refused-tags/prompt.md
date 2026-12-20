---
tags: [skill-creator]
max_turns: 30
timeout_seconds: 900
allowed_tools: [Read, Glob, Grep, Skill, Write, Edit, Bash]
---

REDCap keeps showing red errors under these fields since I pasted in tags from an old email. Arithmetic in conditions is off on this project and I can't change that. Can you fix them and write the fixed versions to fixed_tags.md, one section per field?

1. visit2_date: @UVWINDOW={"anchor":"[visit1_date]","min":28,"max":42}
2. consent_sig: @UVREQUIRED={"when":"[consent]==1 && [age]>=18"}
3. lab_id: @UVALIDATE={'algorithm':'luhn','blockSave':'block'}
4. bmi: @UVASSERT={"assert":"[bmi] = [weight]/([height]*[height])"}
