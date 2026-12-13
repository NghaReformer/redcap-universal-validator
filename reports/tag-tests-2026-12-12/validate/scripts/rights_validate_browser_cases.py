import os, json
from uvb import case, check, Site
GOOD, BAD = "FC1-0589C", "FC1-0589D"
def F(ann="@UVALIDATE", **k): return {"form": "t_main", "ann": ann, **k}
def R(form="130", other="130", group=None): return {"user": "clerk", "rights": {"forms": {"t_main": form, "t_secret": other}, "group_id": group}}
HARD = '@UVALIDATE={"blockSave":"hard"}'
PLAIN = "does not match the expected format"

@case
def survey_words(b):
    """USER_GUIDE.md 904: a respondent sees a plain message, not the technical one of the staff form."""
    s = Site(b); d = {"record_id": F(""), "sid": F(), "fid": F('@UVALIDATE={"pattern":"FC[0-9]-[0-9]{4}[A-Z]"}'), "pool": F('@UVALIDATE={"type":"pooled","idLengths":[8]}', type="notes")}
    s.open(d, survey=True)
    for f, v in (("sid", BAD), ("fid", BAD), ("fid", "FCA"), ("fid", "FC1-05"), ("pool", GOOD + " " + BAD + " ZZ")):
        s.type(f, v).blur(); check(f"survey: {f}={v!r} gets the plain message", PLAIN in s.note(f), s.note(f))

@case
def read_only(b):
    """A form the person may only read, a locked form and a read-only field show the state, hold no save and offer no scan."""
    d = {"record_id": F(""), "sid": F(HARD), "ro": F("@READONLY " + HARD), "other": F("")}
    data = {"1": {"351": {"sid": BAD, "ro": BAD, "other": ""}}}
    for who, o, dis in (("read-only form rights", R("129"), True), ("locked form", dict(R(), locked=True), True), ("edit rights", R(), False)):
        s = Site(b).open(d, data=data, readonly_form=dis, **o)
        check(f"{who}: the saved bad ID is marked", "does not match" in s.note("sid") and s.invalid("sid") == "true", s.note("sid"))
        n = s.page.locator("#sid-tr button:visible").count(); check(f"{who}: scan button {'absent' if dis else 'shown'}", (n == 0) == dis, n)
        check(f"{who}: no scan button at the @READONLY field", s.page.locator("#ro-tr button:visible").count() == 0)
        if dis: s.page.evaluate("dataEntrySubmit('submit-btn-saverecord')"); s.page.wait_for_timeout(100); check(f"{who}: a save is not held", len(s.saves) == 1, (s.saves, s.alerts))
        else:
            s.save(); check(f"{who}: the bad ID holds the save", len(s.saves) == 0 and len(s.alerts) == 1, (s.saves, s.alerts))
            s.type("sid", GOOD).save(); check(f"{who}: a bad @READONLY value does not hold it", len(s.saves) == 1, (s.saves, s.alerts))
        check(f"{who}: nothing threw", not s.errors, s.errors)

@case
def save_paths(b):
    """blockSave hard and confirm on every way a save leaves the form."""
    d = {"record_id": F(""), "sid": F(HARD), "other": F("")}
    for how in ("submit-btn-saverecord", "submit-btn-savecontinue", "submit-btn-savenextform", "Enter in the field", "Enter in another field", "double click", "save and leave", "form.submit event", "click while typing"):
        s = Site(b).open(d, **R()); s.type("sid", BAD)
        if how.startswith("submit"): s.save(how)
        elif how == "Enter in the field": s.page.keyboard.press("Enter")
        elif how == "Enter in another field": s.page.locator('[name="other"]').click(); s.page.keyboard.press("Enter")
        elif how == "double click": s.page.locator('[name="submit-btn-saverecord"]').dblclick()
        elif how == "save and leave": s.page.evaluate("dataEntrySubmit(document.getElementById('submit-btn-saverecord'))")
        elif how == "form.submit event": s.page.evaluate("document.getElementById('form').requestSubmit()")
        else: s.page.locator('[name="sid"]').press("End"); s.page.locator('[name="sid"]').type("9"); s.page.evaluate("document.querySelector('[name=\"submit-btn-saverecord\"]').click()")
        s.page.wait_for_timeout(200); check(f"hard: {how} is held", len(s.saves) == 0 and len(s.alerts) >= 1, (s.saves, s.alerts))
        s.type("sid", GOOD).save(); check(f"hard: after the fix, {how} saves", len(s.saves) == 1, (s.saves, s.alerts))
    s = Site(b).open(d, **R()); s.type("sid", BAD); s.save("submit-btn-cancel"); check("hard: Cancel is not held", len(s.saves) == 1 and not s.alerts, (s.saves, s.alerts))
    s = Site(b).open(dict(d, sid=F('@UVALIDATE={"blockSave":"confirm"}')), **R()); s.type("sid", BAD); s.page.evaluate("window.__confirmAnswer = false"); s.save()
    check("confirm: No keeps the form", len(s.saves) == 0 and len(s.alerts) == 1, (s.saves, s.alerts)); s.page.wait_for_timeout(2100)
    s.page.evaluate("window.__confirmAnswer = true"); s.save(); check("confirm: Yes saves", len(s.saves) == 1 and len(s.alerts) == 2, (s.saves, s.alerts))
    print("   words:", s.alerts)
    s = Site(b).open(dict(d, sid=F("@UVALIDATE")), **R()); s.type("sid", BAD).save(); check("off: the save goes on with no question", len(s.saves) == 1 and not s.alerts, (s.saves, s.alerts))
    s = Site(b).open(d, survey=True); s.type("sid", BAD).save(); check("survey: hard holds Submit", len(s.saves) == 0 and len(s.alerts) == 1, (s.saves, s.alerts)); print("   survey words:", s.alerts)
    for x in ("submit-btn-saveprevpage", "submit-btn-savereturnlater"):
        s = Site(b).open(d, survey=True); s.type("sid", BAD).save(x); check(f"survey: {x} with a bad ID is held too", len(s.saves) == 0, (s.saves, s.alerts))

@case
def far_when(b):
    """A when on another form: advisory, and the page must say where it was read from; a barred person."""
    d = {"record_id": F(""), "sid": F('@UVALIDATE={"when":"[kind]=\'1\'","blockSave":"hard"}'), "mix": F('@UVALIDATE={"when":"[kind]=[flag]","blockSave":"hard"}'), "flag": F(""), "kind": {"form": "t_secret"}}
    data = {"1": {"351": {"kind": "1", "flag": "1"}}}
    for who, o in (("may open the other form", R()), ("may not open the other form", R(other="128"))):
        s = Site(b).open(d, data=data, **o); s.type("sid", BAD).blur(); print("  ", who, "| sid:", s.note("sid"), "| mix:", s.type("mix", BAD).blur().note("mix")); s.save(); print("   saves", len(s.saves), s.alerts)
        check(f"{who}: the bad ID is marked", "does not match" in s.note("sid"), s.note("sid"))
        check(f"{who}: the page says the condition was read when it opened", "kind" in s.note("sid") or "opened" in s.note("sid"), s.note("sid"))
        if "not" in who: check(f"{who}: the field that is not checked says so", s.note("mix").replace("Alt+Down Arrow opens the camera scanner.", "").strip(" |") != "", s.note("mix"))

@case
def lost_click(b):
    """VALIDATE-4: typing and then one click on Save either saves or says why not."""
    for v, why in ((GOOD, "a good ID"), (BAD, "a bad ID")):
        s = Site(b).open({"record_id": F(""), "sid": F(HARD)}, **R()); s.type("sid", v); r = s.page.locator('[name="submit-btn-saverecord"]').bounding_box()
        s.page.mouse.move(r["x"] + 30, r["y"] + 8); s.page.mouse.down(); s.page.mouse.up(); s.page.wait_for_timeout(200)
        check(f"{why}: one click on Save is answered", len(s.saves) + len(s.alerts) == 1, (s.saves, s.alerts))
