"""Site configuration for the Universal REDCap Validation Toolkit documentation site.

Everything the generator needs lives here. To add a page, append a Page(...)
entry and drop the matching fragment in site/content/<slug>.html — the nav,
sitemap, JSON-LD and cross-links all follow automatically.
"""

from dataclasses import dataclass, field

# --- global ----------------------------------------------------------------

BASE_URL = "https://nghareformer.github.io/redcap-universal-validator"
REPO_URL = "https://github.com/NghaReformer/redcap-universal-validator"
RAW_DOCS = f"{REPO_URL}/blob/main/docs"
# The main reference: every tag page links its section, and the footer links it first.
GUIDE_FILE = "action_tag_validation_examples.md"

SITE_NAME = "Universal REDCap Validation Toolkit"
FORMER_NAME = "Universal Field Validator"   # the module's name up to 2.4.x, kept for search
TAGLINE = "Thirteen action tags that check REDCap data as it is entered"
AUTHOR = "Bamenda Center for Health Promotion and Research (CHPR)"
LICENSE_URL = f"{REPO_URL}/blob/main/LICENSE"

# --- search-engine plumbing ------------------------------------------------

# Google Search Console meta-tag verification. Paste the `content` value from
# the tag GSC gives you (Settings -> Ownership verification -> HTML tag).
# Leave empty and no tag is emitted. The HTML-file method works too: drop
# Google's google<hash>.html into site/static/ instead.
GOOGLE_SITE_VERIFICATION = "3Xx8mW5tGXkqZ-Cv-7X73hduncQeIFhcINQMtDNyKJU"

# IndexNow (Bing, Yandex, Seznam, Naver — not Google). The key is published at
# /<key>.txt so those engines can confirm we own the site; that is the design,
# it is not a secret. Submit with: python site/submit_indexnow.py
INDEXNOW_KEY = "67913efd98c5b057d096b9d82c92a6b4"


@dataclass
class Page:
    slug: str            # output path without .html; "index" is the site root
    title: str           # <title>; put the distinctive term FIRST
    heading: str         # <h1>
    description: str     # <meta name="description">, 140-160 chars is the sweet spot
    nav_label: str       # short label for the site nav
    keywords: tuple = ()
    in_nav: bool = True
    priority: str = "0.8"
    # Structured-data type: TechArticle for docs pages, SoftwareApplication for home
    schema_type: str = "TechArticle"
    related: tuple = ()  # slugs cross-linked in the "Related" strip


# --- pages -----------------------------------------------------------------
# Ordered as they appear in the nav.

TAG_SLUGS = ("uvalidate", "uvassert", "uvrequired", "uvunique", "uvchoices", "uvwindow", "uvexists",
             "uvrange", "uvdelta", "uvwriteonce", "uvjustify", "uvcounter", "uvconfirm")

PAGES = [
    Page(
        slug="index",
        title=f"{SITE_NAME} — thirteen REDCap action tags that check data as it is entered",
        heading=SITE_NAME,
        description=(
            "A REDCap external module with thirteen action tags: ID checks, cross-field rules, "
            "uniqueness and lookups, dates, growth references, locked values, reasons, counters "
            "and double entry."
        ),
        nav_label="Overview",
        keywords=("REDCap", "external module", "action tag", "field validation", "data quality",
                  "check digit", "ISO 7064", "growth reference", "clinical data management",
                  FORMER_NAME),
        priority="1.0",
        schema_type="SoftwareApplication",
        related=TAG_SLUGS,
    ),
    Page(
        slug="uvalidate",
        title="@UVALIDATE — check-character and regex field validation in REDCap",
        heading="@UVALIDATE",
        description=(
            "@UVALIDATE is a REDCap action tag that checks an ID's check character (ISO/IEC 7064, "
            "Damm, Verhoeff, Luhn, GS1 and others), its format pattern, or both, live as the value "
            "is typed."
        ),
        nav_label="@UVALIDATE",
        keywords=("@UVALIDATE", "REDCap action tag", "check character", "check digit",
                  "ISO/IEC 7064", "Damm", "Verhoeff", "Luhn", "regex validation"),
        related=("uvassert", "uvunique", "index"),
    ),
    Page(
        slug="uvassert",
        title="@UVASSERT — cross-field constraint validation in REDCap",
        heading="@UVASSERT",
        description=(
            "@UVASSERT is a REDCap action tag that marks a field invalid unless a condition across "
            "fields holds, such as date order, a dose limit or a value typed twice. It is checked "
            "live, and blockSave can hold the save."
        ),
        nav_label="@UVASSERT",
        keywords=("@UVASSERT", "REDCap action tag", "cross-field validation",
                  "constraint", "conditional logic", "confirm value"),
        related=("uvrequired", "uvalidate", "index"),
    ),
    Page(
        slug="uvrequired",
        title="@UVREQUIRED — conditional required fields in REDCap",
        heading="@UVREQUIRED",
        description=(
            "@UVREQUIRED is a REDCap action tag that makes a field required, always or only while "
            "a condition is true, and can hold the save instead of only warning as REDCap's own "
            "required flag does."
        ),
        nav_label="@UVREQUIRED",
        keywords=("@UVREQUIRED", "REDCap action tag", "conditional required",
                  "required field", "block save"),
        related=("uvassert", "uvchoices", "index"),
    ),
    Page(
        slug="uvunique",
        title="@UVUNIQUE — enforce unique field values across REDCap records",
        heading="@UVUNIQUE",
        description=(
            "@UVUNIQUE is a REDCap action tag that checks a value against the other records when "
            "it is entered or changed, with project, DAG, event or record scope, composite keys "
            "and other fields to search."
        ),
        nav_label="@UVUNIQUE",
        keywords=("@UVUNIQUE", "REDCap action tag", "unique field", "duplicate check",
                  "cross-record uniqueness", "data access group"),
        related=("uvalidate", "uvassert", "index"),
    ),
    Page(
        slug="uvchoices",
        title="@UVCHOICES — dynamic choice filtering for REDCap radio, dropdown and checkbox fields",
        heading="@UVCHOICES",
        description=(
            "@UVCHOICES is a REDCap action tag that shows or hides single choices of a radio, "
            "dropdown or checkbox field while a condition on other fields holds, such as a site "
            "list that follows the country chosen above it."
        ),
        nav_label="@UVCHOICES",
        keywords=("@UVCHOICES", "REDCap action tag", "dynamic choices", "cascading dropdown",
                  "HIDECHOICE", "choice filtering"),
        related=("uvrequired", "uvunique", "index"),
    ),
    Page(
        slug="uvwindow",
        title="@UVWINDOW — visit windows and no-future-date checks for REDCap date fields",
        heading="@UVWINDOW",
        description=(
            "@UVWINDOW is a REDCap action tag that checks a date lies in a window around another "
            "date, today or a fixed date, such as a visit 21 to 35 days after baseline, falls in a "
            "calendar period, or is not in the future or the past."
        ),
        nav_label="@UVWINDOW",
        keywords=("@UVWINDOW", "REDCap action tag", "visit window", "date validation",
                  "future date", "longitudinal study"),
        related=("uvassert", "uvrequired", "index"),
    ),
    Page(
        slug="uvexists",
        title="@UVEXISTS — check that a value already exists in a REDCap project",
        heading="@UVEXISTS",
        description=(
            "@UVEXISTS is a REDCap action tag that checks a value is already saved in the "
            "project, such as a specimen ID registered on another form or an existing record ID."
        ),
        nav_label="@UVEXISTS",
        keywords=("@UVEXISTS", "REDCap action tag", "referential integrity", "lookup",
                  "specimen ID", "record ID check"),
        related=("uvunique", "uvassert", "index"),
    ),
    Page(
        slug="uvrange",
        title="@UVRANGE — plausible ranges for lab values and vital signs in REDCap",
        heading="@UVRANGE",
        description=(
            "@UVRANGE is a REDCap action tag that checks a number against a soft range that asks "
            "before saving an unusual value and a hard range that holds an implausible one, child "
            "growth z-scores against the WHO references included."
        ),
        nav_label="@UVRANGE",
        keywords=("@UVRANGE", "REDCap action tag", "range check", "plausibility check",
                  "lab values", "vital signs", "soft and hard limits"),
        related=("uvassert", "uvrequired", "index"),
    ),
    Page(
        slug="uvdelta",
        title="@UVDELTA — limit how far a value may change between REDCap visits",
        heading="@UVDELTA",
        description=(
            "@UVDELTA is a REDCap action tag that limits how far a number may move from an earlier "
            "value, such as a weight that may change by at most 10% since the previous visit."
        ),
        nav_label="@UVDELTA",
        keywords=("@UVDELTA", "REDCap action tag", "change check", "delta check",
                  "longitudinal data", "previous visit", "repeating instruments"),
        related=("uvrange", "uvassert", "index"),
    ),
    Page(
        slug="uvwriteonce",
        title="@UVWRITEONCE — lock a REDCap field after its first save",
        heading="@UVWRITEONCE",
        description=(
            "@UVWRITEONCE is a REDCap action tag that locks a field once a value is saved, such as a "
            "consent date or a randomisation arm, while named user roles can still correct it."
        ),
        nav_label="@UVWRITEONCE",
        keywords=("@UVWRITEONCE", "REDCap action tag", "write once", "lock field",
                  "read-only after save", "user roles", "audit trail"),
        related=("uvrequired", "uvassert", "index"),
    ),
    Page(
        slug="uvjustify",
        title="@UVJUSTIFY — save a REDCap form with a reason for a broken rule",
        heading="@UVJUSTIFY",
        description=(
            "@UVJUSTIFY is a REDCap action tag that lets a form save when another rule on a field is "
            "broken, once a reason is written in a field you name, and reports those findings apart."
        ),
        nav_label="@UVJUSTIFY",
        keywords=("@UVJUSTIFY", "REDCap action tag", "justification", "reason for change",
                  "override validation", "data quality", "audit trail"),
        related=("uvrange", "uvdelta", "index"),
    ),
    Page(
        slug="uvcounter",
        title="@UVCOUNTER — number REDCap records for consecutive or systematic sampling",
        heading="@UVCOUNTER",
        description=(
            "@UVCOUNTER is a REDCap action tag that numbers the records that meet a condition in the "
            "order they are saved, per site, user or event, so a study can enrol every 5th person screened."
        ),
        nav_label="@UVCOUNTER",
        keywords=("@UVCOUNTER", "REDCap action tag", "systematic sampling", "consecutive enrolment",
                  "sequence number", "screening log", "every nth"),
        related=("uvunique", "uvassert", "index"),
    ),
    Page(
        slug="uvconfirm",
        title="@UVCONFIRM — double data entry of a REDCap field, typed twice and compared",
        heading="@UVCONFIRM",
        description=(
            "@UVCONFIRM is a REDCap action tag for double entry: a value such as a phone number or "
            "an ID is typed twice, the first entry is hidden, and the save is held until the two match."
        ),
        nav_label="@UVCONFIRM",
        keywords=("@UVCONFIRM", "REDCap action tag", "double data entry", "re-enter field",
                  "confirm phone number", "typing errors", "data quality"),
        related=("uvalidate", "uvunique", "index"),
    ),
    Page(
        slug="install",
        title="Install the Universal REDCap Validation Toolkit (REDCap external module)",
        heading="Installing the module",
        description=(
            "How to install, upgrade and enable the Universal REDCap Validation Toolkit external module: "
            "versions, the module folder, the tables and crons it creates, project settings and the "
            "opt-in Validation scan."
        ),
        nav_label="Install",
        keywords=("REDCap module install", "external module", "REDCap administrator"),
        priority="0.6",
        related=("index",) + TAG_SLUGS[:2],
    ),
    Page(
        slug="camera-scan",
        title="Scan QR codes and barcodes into REDCap fields in the browser",
        heading="Camera scanning",
        description=(
            "A Scan button on REDCap fields reads QR codes, Data Matrix codes and barcodes with a "
            "phone or computer camera, one code or a rack of tubes at a time, and checks each ID."
        ),
        nav_label="Camera scan",
        keywords=("REDCap barcode", "REDCap QR code", "barcode scanner", "@BARCODE-APP",
                  "specimen tracking", "camera scanning", "Data Matrix", "@UVALIDATE"),
        priority="0.7",
        related=("uvalidate", "install", "index"),
    ),
    Page(
        slug="ai-skill",
        title="REDCap validation agent skill for Claude Code, Codex and Gemini CLI",
        heading="Agent skill for coding agents",
        description=(
            "redcap-validation-architect teaches Claude Code, Codex, Gemini CLI and Antigravity to "
            "write, lint and test REDCap @UV validation tags and tag a data dictionary."
        ),
        nav_label="AI agent skill",
        keywords=("REDCap AI", "agent skill", "Claude Code skill", "Codex skill", "Gemini CLI skill",
                  "Antigravity", "Agent Skills", "REDCap data dictionary", "REDCap validation",
                  "action tags", "redcap-validation-architect"),
        priority="0.7",
        related=("index", "install", "uvalidate", "uvwindow", "uvrange"),
    ),
]

PAGES_BY_SLUG = {p.slug: p for p in PAGES}
