---
tags: [skill-creator]
max_turns: 30
timeout_seconds: 900
allowed_tools: [Read, Glob, Grep, Skill, Write, Edit, Bash]
---

hey, attached is the data dictionary for our TB cohort (study_dictionary.csv). can you add Universal Validator rules to it? protocol: study_id is TB + 5 digits + an ISO 7064 Mod 37,36 check character, and it must be unique. enrolment has to be within 14 days of screening. weight_kg: plausible 25-250, usual 40-120. the week 8 follow-up visit is day 49-63 after enrolment, and fu_weight_kg shouldn't move more than 15% from the baseline weight. our server runs module 2.6.2, arithmetic and event/instance references are both off. save the edited dictionary as study_dictionary_tagged.csv next to the original.

Input files: study_dictionary.csv
