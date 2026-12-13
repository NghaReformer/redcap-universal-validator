"""Writes dictionary_170.csv: the fields for the live checks of @UVALIDATE in pid 170."""
import csv, os
H = ["Variable / Field Name", "Form Name", "Section Header", "Field Type", "Field Label", "Choices, Calculations, OR Slider Labels", "Field Note", "Text Validation Type OR Show Slider Number", "Text Validation Min", "Text Validation Max", "Identifier?", "Branching Logic (Show field only if...)", "Required Field?", "Custom Alignment", "Question Number (surveys only)", "Matrix Group Name", "Matrix Ranking?", "Field Annotation"]
W = '@UVALIDATE={"when":"[m_kind]=\'1\'"}'
F = [("record_id", "t_main", "text", "Record ID", "", ""), ("m_kind", "t_main", "radio", "Kind", "1, Tube | 2, Other", ""), ("sid", "t_main", "text", "Sample ID", "", '@UVALIDATE={"blockSave":"hard"}'),
     ("fid", "t_main", "text", "Form ID", "", '@UVALIDATE={"pattern":"FC[0-9]-[0-9]{4}[A-Z]","blockSave":"hard"}'), ("a_id", "t_main", "text", "Same tag, this form", "", W),
     ("far", "t_main", "text", "Condition on the other form", "", '@UVALIDATE={"when":"[o_kind]=\'1\'","blockSave":"hard"}'), ("pool", "t_main", "notes", "Rack", "", '@UVALIDATE={"type":"pooled","blockSave":"hard"}'),
     ("tpool", "t_main", "text", "Rack in one line", "", '@UVALIDATE={"type":"pooled","idLengths":[8]}'), ("punct", "t_main", "text", "Comma after the tag", "", "@UVALIDATE, @INLINE"), ("ro", "t_main", "text", "Read only", "", '@READONLY @DEFAULT="FC1-0589D" @UVALIDATE={"blockSave":"hard"}'),
     ("lim", "t_main", "text", "Limit", "", "@CHARLIMIT=6 @UVALIDATE"), ("lim2", "t_main", "text", "Limit after an apostrophe", "", "Patient's ID @CHARLIMIT=6 isn't long @UVALIDATE"), ("vary", "t_main", "text", "Site code", "", '@UVALIDATE={"algorithm":"none","pattern":"[A-Z]{2,3}T[0-9]{4}"}'),
     ("noalg", "t_main", "text", "Empty algorithm", "", '@UVALIDATE={"algorithm":""}'), ("cls", "t_main", "text", "Escapes in a class", "", '@UVALIDATE={"algorithm":"none","pattern":"[\\\\d\\\\s]{3}"}'), ("lastid", "t_main", "text", "Last ID", "", "@UVALIDATE"),
     ("o_kind", "t_other", "radio", "Other kind", "1, Tube | 2, Other", ""), ("o_id", "t_other", "text", "ID on the other form", "", "@UVALIDATE"), ("b_id", "t_secret", "text", "Same tag, secret form", "", W)]
with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "dictionary_170.csv"), "w", newline="", encoding="utf-8") as f:
    w = csv.writer(f); w.writerow(H)
    for n, form, t, l, c, a in F: w.writerow([n, form, "", t, l, c, "", "", "", "", "", "", "", "", "", "", "", a])
