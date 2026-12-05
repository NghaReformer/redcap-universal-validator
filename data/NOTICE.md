# Notice: parts of this module that are not under its MIT licence

The module's own code is under the MIT licence in `LICENSE` at the module
root. This file lists what the module ships that comes from somewhere else,
where each part sits, and the terms its source states. It quotes only what the
sources and the files beside it say. It is not legal advice, and the last
section lists what the owner of the module still has to confirm.

## 1. WHO growth tables

| | WHO Child Growth Standards (2006) | WHO Growth Reference for 5 to 19 years (2007) |
|---|---|---|
| Tables | `who-wfa`, `who-lhfa`, `who-bfa`, `who-hcfa`, `who-acfa`, `who-ssfa`, `who-tsfa`, `who-wfl`, `who-wfh` | `who2007-wfa`, `who2007-hfa`, `who2007-bfa` |
| Taken from | `data-raw/growthstandards/*.txt` of the WHO `anthro` R package, https://github.com/WorldHealthOrganization/anthro, commit `b776d8a12b1c97369c748b561159fd2ec4f4db58` | `data-raw/growthstandards/*.txt` of the WHO `anthroplus` R package, https://github.com/WorldHealthOrganization/anthroplus, commit `7cfcdb39026e9a55de55732bc3cf14c82261bcf7` |
| Licence the package states | GPL-3 | GPL (>= 3) |
| Copyright | World Health Organization | World Health Organization |
| Modified | 2026-10-10: put into the module's table format, numbers unchanged | 2026-10-10: put into the module's table format, numbers unchanged |

Where the numbers sit in this module:

- `data/references/who/*.json`: the LMS parameters, converted to the module's
  table format with `data/references/convert.php` on 2026-10-10. The numbers
  are unchanged; only the layout differs. `data/references/who/README.md` lists
  each source file and its table.
- `js/growth/*.js`: one script per table, written from the JSON file by
  `tools/build_growth_rows.php` so that a browser can cache the rows. Each is a
  copy of its table and says so in its first lines, with the source, the date
  it was modified and the licence.

These files stay under the GNU General Public License version 3, the text of
which is `data/references/who/LICENSE`. The MIT licence of the module does not
apply to them. `data/references/index.json` records the source, the commit,
the licence and the date of modification (`modified`) of each table under
`sources`. GPL-3 section 5(a) asks a modified copy to say that it was modified
and to give a date; a later change to a table must update `modified`, and
`tools/build_growth_rows.php` refuses a bundled table whose source has none.

`tests/who_golden.json`, in the source repository, holds z-scores that WHO's
own R code computed from these packages (`tools/who_golden.R` writes it).

## 2. The normal distribution functions

A percentile needs the standard normal distribution function and its inverse.
The module computes them in `GrowthReference::normalCdf()` and
`GrowthReference::normalQuantile()` (`php/GrowthReference.php`) and in
`QRID_growthNormalCdf` and `QRID_growthNormalQuantile` (`js/engine.js`,
`js/engine.min.js`).

The algorithms are published:

- W. J. Cody, "Rational Chebyshev approximations for the error function",
  Mathematics of Computation 23 (1969), 631-637, and the routine ANORM of
  W. J. Cody, "Algorithm 715: SPECFUN", ACM Transactions on Mathematical
  Software 19 (1993), 22-32.
- M. J. Wichura, "Algorithm AS 241: The percentage points of the normal
  distribution", Applied Statistics 37 (1988), 477-484 (routine PPND16).

The module's four functions were written to follow the way R computes
`pnorm()` and `qnorm()`, with the same constants, branches and cut-offs, and
the tests hold them to R's results (`tests/growth_normal_golden.json`, written
by `tools/normal_golden.R`). R is distributed under the GNU General Public
License, version 2 or version 3.

## 3. The code reader of the camera Scan button

The Scan button on `@UVALIDATE` fields reads QR codes and barcodes with
zxing-wasm 3.1.8, copied unchanged from its npm package into
`js/vendor/zxing-wasm/`:

| File | What it is | Licence |
|---|---|---|
| `zxing-reader.js` | The reader build of zxing-wasm, https://github.com/Sec-ant/zxing-wasm | MIT, Copyright (c) 2023 Ze-Zheng Wu (`LICENSE-zxing-wasm.txt`) |
| `zxing_reader.wasm` | WebAssembly compiled from zxing-cpp commit `f66b8ab4909e2ce33a1dc68add372e8d2ef99007`, https://github.com/zxing-cpp/zxing-cpp | Apache License 2.0 (`LICENSE-zxing-cpp.txt`) |

`js/vendor/zxing-wasm/NOTICE.md` names the sources, and
`js/vendor/zxing-wasm/VENDOR.json` records the npm tarball, its integrity hash
and the sha256 of every file. The CI package job refuses an archive whose
copies differ from those hashes. Both licences allow shipping the files with
the module; keep the two licence files and the notice beside them.

## 4. What the owner still has to confirm

Nobody has confirmed the points below. Until they are settled, treat the
module as MIT code shipped together with GPL-3 data, not as MIT throughout.

1. **GPL-3 tables inside an MIT module.** Whether shipping the WHO tables in
   the same archive as the MIT code is acceptable to the owner and to the
   REDCap External Module Repository, or whether the tables should be
   distributed apart from the module (an administrator can already load
   tables from a folder named in the module's settings). What was checked on
   2026-11-21: GPL-3 section 5 says that including a covered work in an
   aggregate "does not cause this License to apply to the other parts of the
   aggregate", and the Repository's Module Review Guidelines (section 2b) say
   "MIT License is preferred, but Apache License 2.0 and GNU GPLv3 licenses
   are also acceptable". Neither says how a module that mixes the two is
   judged.
2. **The Repository's Shared Content Agreement.** The submission survey asks
   the submitter to warrant that they "own or have the necessary licenses,
   rights, consents, and permissions to publish" what they submit, and, where
   the content is not a derivative work of REDCap, to grant Vanderbilt a
   "worldwide, non-exclusive, royalty-free, sublicenseable and transferable
   license". The GPL-3 WHO tables cannot be sublicensed by the module's owner
   (GPL-3 section 2), and the same holds for any table added later under a
   Creative Commons licence. Whether that clause reaches the bundled tables,
   and what to tell Vanderbilt about them, is for the owner's legal office to
   settle before the module is submitted.
3. **WHO's own terms.** This notice repeats the licence the two R packages
   state. Whether WHO publishes the growth standards themselves under other or
   further terms was not checked here.
4. **The normal distribution functions.** Whether code written to follow R's
   `pnorm()` and `qnorm()` step for step is a work derived from R, and so
   under R's licence. If it is, the choices are to say so for those four
   functions, or to write them again from the two papers without R's source.
   The terms under which the Royal Statistical Society published Algorithm
   AS 241 were not checked here either.
