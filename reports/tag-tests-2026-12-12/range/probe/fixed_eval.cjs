const fs = require('fs'); global.window = global; global.document = { readyState: 'loading', addEventListener() {}, getElementById() { return null; }, querySelector() { return null; }, querySelectorAll() { return []; } };
require(process.argv[4] || '../../../../js/engine.js'); const R = window.INSPIREUniversalValidator.rangeLogic;
fs.writeFileSync(process.argv[3], JSON.stringify(JSON.parse(fs.readFileSync(process.argv[2], 'utf8')).map(([s, v]) => { const r = R.verdict(s, v); return [r.tier, r.reason]; })));
