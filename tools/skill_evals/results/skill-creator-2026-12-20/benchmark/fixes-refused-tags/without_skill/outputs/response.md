I've fixed all four tags and put them in `fixed_tags.md`, with one section per field. Each section says what was wrong and what I changed.

- **visit2_date**: the tag itself is valid, so it stays the same. The red error is most likely curly quotes from the email. Retype the quote marks in REDCap. If it's still red, check that `visit1_date` exists under exactly that name. If the two fields are on different events, the anchor needs the event prefix.
- **consent_sig**: changed `&&` to `and`, because REDCap logic doesn't accept `&&`. I also quoted the choice code: `"[consent]='1' and [age]>=18"`.
- **lab_id**: single quotes aren't valid JSON, so I changed them to double quotes. I also set `blockSave` to `true` instead of `"block"`. I chose to block the save because that's stricter for an ID. If you only want a warning, use `false`.
- **bmi**: the original formula uses `/` and `*` inside a condition. Arithmetic in conditions is off on this project, so that tag can't work in any form. I replaced it with a range check that uses only comparisons: `[bmi]>=10 and [bmi]<=80`. Set the limits to suit your protocol.

  To get the BMI value itself right, make `bmi` a Calculated field. The file gives the equation for height in metres and for height in centimetres. I didn't know which unit you use.

I wrote these from general knowledge of REDCap logic and JSON. I couldn't check them against this module's documentation, so check that each red error is gone once you've pasted the tags in. One thing I couldn't confirm is whether `blockSave` accepts `true`.
