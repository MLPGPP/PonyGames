/**
 * Pony Games <-> Google Sheet
 *
 * The team's own "source" tab, both ways. Its layout stays as it is: one row
 * per build, the id formula in column A, the link and mirror formulas.
 *
 * Sheet -> site (onSheetEdit): only builds the sheet marks as broken, lost or
 * removed go off the site by themselves. New games and new versions never come
 * to the site by themselves (the ids in "source" can move when a row is added
 * above): add them in the admin, Games -> Compare with the sheet ("Games only in
 * the sheet", "Missing versions"), or "Add versions from the sheet" in a game.
 * Site -> sheet: a game added on the site gets a row at the bottom (the next id),
 * a new version of a game a row right below that game's rows (same name, same id).
 * The script makes no notes in the sheet any more: what the site did is in Admin
 * -> Log. Old notes: run removeScriptNotes once.
 *
 * Edits wait until nobody edited that game for SEND_AFTER_MINUTES (3)
 * minutes, so a row can be filled in first; then the game's rows as they are
 * at that moment go to the site (sendWaitingEdits, every minute; "Run"
 * sendWaitingEditsNow to send them at once). After updating this script, run
 * installEditTrigger once more (it adds the every-minute trigger).
 * When the site can't take an edit, the cell gets a note starting with
 * "Pony Games:" that says why.
 *
 * Game info (SHARED_COLUMNS: age restriction, screenshots, common tags,
 * characters, jam) edited in one row is copied to all rows of that game.
 * Everything else is per build. On every sync, an empty ("?" or blank) cell
 * in FILL_COLUMNS gets the value of the game's newest build that has one.
 * The site makes the game's status, dates, engines, playtime and makers from
 * all builds together (inc/sheet_source.php, src_aggregate).
 *
 * Site -> sheet (doPost, "changes"): game info goes into all rows of the
 * game; status, engine, release date and playtime only fill empty cells; the
 * rest only goes into cells that still held the old value (or "?"/empty), so
 * builds that differ on purpose keep their own value. In the description a
 * new line is two spaces (and two spaces are a new line on the site).
 * Cells with a formula are never written. A game added on the site gets a new row at the bottom.
 * Downloads with an archive build id made or changed on the site go into the
 * row with that build id (or a new row at the bottom). "screenshots id" is
 * the game's picture folder s/<id>/ on the site, both ways.
 *
 * Besides that, the site can keep a full read-only copy of its list in the
 * tab "site" (ALLOWED_TABS); that tab is rewritten on every change.
 *
 * The tab "mods" (MODS_TAB) holds the pony mods of the site, both ways: the
 * site writes it (after every change of its mods), and an edit there goes to
 * the site at once. One row per download; column A is the mod's id. A new row
 * with a name and no id becomes a new mod (its id is written in column A).
 *
 * Games whose builds have different descriptions: Admin → Games → "Compare
 * with the sheet" → "Different descriptions" on the site (the old tab
 * "different descriptions" in the sheet isn't used anymore, it can go).
 *
 * Careful: the ids come from the order of the names in "source". A new name
 * in a row ABOVE other games moves their ids; the site then refuses edits for
 * those games (the name won't match). Add new games at the bottom. (Pasting
 * several names at once doesn't rename the other rows of those games.)
 *
 * No passwords in this code: anyone who can copy the sheet gets a copy of
 * this script. The site checks who sends an edit with a Google identity
 * token instead (signed by Google, only for the account that installed the
 * edit trigger), and the password for site -> sheet is in the script's
 * properties, not in the code.
 *
 * Setup (once):
 *   1. In the sheet: Extensions -> Apps Script. Paste this whole file
 *      (replacing what's there) and save.
 *   2. Project Settings (gear, left) -> tick "Show appsscript.json manifest
 *      file in editor". Open appsscript.json and add this (keep what's there,
 *      like "timeZone" and "webapp"):
 *        "oauthScopes": [
 *          "https://www.googleapis.com/auth/spreadsheets",
 *          "https://www.googleapis.com/auth/script.external_request",
 *          "https://www.googleapis.com/auth/script.scriptapp",
 *          "https://www.googleapis.com/auth/script.container.ui",
 *          "https://www.googleapis.com/auth/userinfo.email",
 *          "openid"
 *        ],
 *   2b. Project Settings -> Script properties -> Add: SECRET = a long random
 *      password; put the same one in the site's .env as SHEET_WEBHOOK_SECRET.
 *      (Only for a test site behind a password, like dev.kaasy.nl: also
 *      SITE_LOGIN = user:password.)
 *      In the site's .env put the Google account that runs step 5 as
 *      SHEET_EDITORS=you@gmail.com (several: comma between).
 *   3. Deploy -> New deployment -> type "Web app".
 *      Execute as: Me. Who has access: Anyone. Click Deploy and allow access.
 *   4. Copy the web app URL (ends in /exec) into the site's .env as
 *      SHEET_WEBHOOK_URL.
 *   5. Put the site's address in SITE_URL below, save, then pick
 *      "installEditTrigger" in the function list at the top and click Run
 *      (once; allow access). From then on edits in "source" go to the site.
 *   6. In /admin/ -> Games, press "Sync now" once.
 *
 * After changing this script: Deploy -> Manage deployments -> edit (pencil)
 * -> Version: New version -> Deploy. (The URL stays the same.)
 */

// the password for site -> sheet, and SITE_LOGIN: in Project Settings -> Script properties (not here: copies of the sheet copy this code)
function setting_(name) {
  return String(PropertiesService.getScriptProperties().getProperty(name) || '').trim();
}
/** Proof for the site of who sends an edit: a Google identity token (only the account's email, no access to anything) */
function identity_() {
  const token = ScriptApp.getIdentityToken();
  if (!token) throw new Error('no identity token: add "openid" to oauthScopes in appsscript.json and run installEditTrigger again');
  return token;
}
// the site, for sheet -> site (no slash at the end), e.g. 'https://pony.games'
const SITE_URL = 'https://pony.games';
// a test site behind a password (like dev.kaasy.nl): Script properties -> SITE_LOGIN = user:password
// the team's tab, and where its header and data start
const SOURCE_TAB = 'source';
const HEADER_ROW = 1;   // column names
const LABEL_ROW = 2;    // names under a header (telegram, mare.by, Scrogne…)
const FIRST_ROW = 3;    // first game row
// the columns the site uses: the header, or the label under it (lowercase)
const SYNC_COLUMNS = ['id', "name's", 'version', 'platform', 'telegram', 'mare.by', 'status', 'engine', 'source link',
  'archive build id', 'age restriction', 'short description or pitch', 'common tags', 'creator(s) \\ publisher',
  'release date', 'type', 'characters', 'playtime', 'added to the sheet', 'scrogne', 'windows logic', 'screenshots id',
  // the rest of a version's row, kept on the site too (inc/version_fields.php)
  'distributing platform', 'distributing', 'screenshots', 'developed for jam', 'languages', 'md5', 'additional information'];
// the site's ★ per version ("yes" or empty): written by the site only (inc/sheet_source.php src_version_meta()).
// Not in SYNC_COLUMNS: editing it in the sheet sends nothing to the site. Add a column with this header to use it.
const RECOMMENDED_COLUMN = 'recommended';
// sheet status -> status on the site (the same as in inc/sheet_source.php)
const STATUS_GROUP = {
  'released': 'Released', 'beta': 'In Development', 'demo': 'In Development', 'concept': 'Upcoming',
  'storepage': 'Upcoming', 'discontinued': 'Cancelled', 'cancelled': 'Cancelled',
};
// Game info: the same in all its rows. An edit in one row is copied to the other rows
// with the same id (and a change on the site goes into all of them).
const SHARED_COLUMNS = ['age restriction', 'screenshots', 'screenshots id', 'common tags', 'characters', 'developed for jam'];
// Per build, but an empty cell ("?" or blank) gets the value of the game's newest
// build that has one, on every sync. (Version, platform, links, build id, status,
// release date, type and added are never filled in from another build.)
const FILL_COLUMNS = SHARED_COLUMNS.concat(['engine', 'playtime', 'creator(s) \\ publisher', 'short description or pitch']);
const DATE_COLUMNS = ['release date', 'added to the sheet'];
const NOTE_PREFIX = 'Pony Games: ';
// edits in "source" wait this long without new edits to that game before they go to the site,
// so a row can be filled in (and new rows get their id formula) first. Checked every minute.
const SEND_AFTER_MINUTES = 3;
// the type a game's rows get when the game is deleted on the site (its rows stay, so the ids don't move)
const DELETED_TYPE = 'Deleted from site';
// the full copy of the site's list (rewritten every time; not "source"), and the pony mods
const ALLOWED_TABS = ['site', 'mods'];
// The pony mods (data/mods.json on the site), both ways: the site writes this tab,
// and an edit here goes to the site. One row per download; column A is the mod's id.
const MODS_TAB = 'mods';
// a mod's own info: the same in all its rows (an edit in one row is copied to the others)
const MODS_SHARED = ['name', 'base game', 'age restriction', 'distributing', 'mod page', 'short description', 'install',
  'characters', 'added', 'hidden'];
// info a download (version) can have of its own; the mod's is in its first row. An edit in the first row goes
// to the mod's other rows that had the same value (not to a row with its own value)
const MODS_PER_DOWNLOAD = ['status', 'game version', 'requires', 'creator(s)', 'description', 'tags', 'release date'];
// columns of the tab "mods" that get the dropdown chips of the same column in "source" ("platform" not: a mod's
// download can run on several platforms, "windows, linux", which the one-choice dropdown of "source" refuses)
const MODS_CHIPS = ['status', 'age restriction', 'distributing', 'characters'];
// dropdowns in the tab "mods" where "source" has none (other values are allowed, they get a small warning mark)
const MODS_LISTS = {
  'status': ['released', 'beta', 'demo', 'concept', 'discontinued', '?'],
  'age restriction': ['SFW', 'NSFW', '?'],
  'distributing': ['ftp', 'paid', 'subscribe', '?'],
  'type': ['download', 'web', 'source'],
  'distributing platform': ['Modrinth', 'CurseForge', 'Nexus Mods', 'GitHub', 'GameBanana', 'Steam Workshop', 'Thunderstore',
    'ModDB', 'Planet Minecraft', 'Website', 'Cloud storage', 'Archive'],
  'hidden': ['yes'],
};
// Real dropdown chips (with their colours) are copied from this tab, from the
// column with the same header (status, platforms, engine…). Columns it doesn't
// have get coloured text instead.
const CHIPS_FROM_TAB = 'source';
const CHIP_COLUMNS = ['status', 'platforms', 'engine'];

function doPost(e) {
  let body;
  try {
    body = JSON.parse(e.postData.contents);
  } catch (err) {
    return reply_({ ok: false, error: 'not JSON' });
  }
  const secret = setting_('SECRET');
  if (!body || secret.length < 16 || body.secret !== secret) {
    return reply_({ ok: false, error: 'wrong secret' });
  }
  if (body.action === 'changes') return reply_(applyChanges_(body));
  if (body.action === 'nextId') return reply_({ ok: true, nextId: nextId_() });
  if (body.action === 'export') return reply_(exportGames_());
  if (body.action === 'setCells') return reply_(setCells_(body));
  const tabName = String(body.tab || 'site');
  if (ALLOWED_TABS.indexOf(tabName) === -1) {
    return reply_({ ok: false, error: 'the tab "' + tabName + '" is not in ALLOWED_TABS' });
  }
  const header = body.header || [];
  const rows = (body.rows || []).map(function (r) {
    // same length as the header, and text that looks like a formula stays text
    const out = [];
    for (let i = 0; i < header.length; i++) {
      let v = r[i] === undefined || r[i] === null ? '' : r[i];
      if (typeof v === 'string' && /^[=+\-@]/.test(v)) v = "'" + v;
      out.push(v);
    }
    return out;
  });

  const lock = LockService.getScriptLock();
  lock.waitLock(30000);
  try {
    const ss = SpreadsheetApp.getActiveSpreadsheet();
    const sheet = ss.getSheetByName(tabName) || ss.insertSheet(tabName);
    sheet.clear(); // contents and formatting; the formatting is put back below
    sheet.getRange(1, 1, sheet.getMaxRows(), sheet.getMaxColumns()).clearDataValidations(); // old dropdowns too
    sheet.clearConditionalFormatRules();
    const all = [header].concat(rows);
    // make room, then write everything at once
    if (sheet.getMaxRows() < all.length) sheet.insertRowsAfter(sheet.getMaxRows(), all.length - sheet.getMaxRows());
    if (sheet.getMaxColumns() < header.length) sheet.insertColumnsAfter(sheet.getMaxColumns(), header.length - sheet.getMaxColumns());
    sheet.getRange(1, 1, all.length, header.length).setValues(all);
    format_(sheet, header, rows.length, body.links || {});
    if (tabName === MODS_TAB) formatMods_(sheet, header, rows);
  } finally {
    lock.releaseLock();
  }
  return reply_({ ok: true, rows: rows.length, nextId: nextId_() });
}

/* ---------- look: the same style as the "source" tab ---------- */

// column widths in pixels, by header name
const WIDTHS_ = {
  'id': 45, 'title': 240, 'page': 90, 'made by': 150, 'status': 115, 'release date': 95, 'added': 95,
  'engine': 95, 'platforms': 120, 'genres': 160, 'tags': 160, 'warnings': 130, 'characters': 140,
  'playtime': 80, 'short description': 260, 'description': 320, 'website': 200, 'downloads': 300,
  'cover picture': 110, 'pictures': 70, 'videos': 140,
  // the tab "mods"
  'name': 200, 'base game': 130, 'game version': 90, 'requires': 120, 'version': 80, 'label': 100, 'download link': 240,
  'type': 80, 'creator(s)': 140, 'mod page': 200, 'install': 260, 'hidden': 60,
  'distributing platform': 130, 'age restriction': 90, 'distributing': 85, 'platform': 110,
};
// coloured "chips" like the dropdowns in "source": [text, background, text colour]
const STATUS_COLORS_ = [
  ['Released', '#e8eaed', '#202124'],
  ['In Development', '#fde7c2', '#7a4a00'],
  ['Upcoming', '#d4e9fd', '#0b4a8b'],
  ['Cancelled', '#3d3d3d', '#ffffff'],
];
const PLATFORM_COLORS_ = [
  ['Windows', '#bfe1f6', '#0a53a8'], ['Linux', '#bfe1f6', '#0a53a8'], ['OSX', '#bfe1f6', '#0a53a8'],
  ['Android', '#e6cff2', '#5a3286'], ['Web', '#e8eaed', '#202124'], ['Flash', '#ffe5a0', '#473821'],
  ['Source code', '#d4edbc', '#11734b'], ['VR', '#473822', '#ffe5a0'],
];

function format_(sheet, header, count, links) {
  const cols = header.length;
  const last = count + 1;
  const col = function (name) { return header.indexOf(name) + 1; };
  const body = sheet.getRange(2, 1, Math.max(count, 1), cols);

  sheet.setTabColor('#0f9d58');
  sheet.setFrozenRows(1);
  sheet.setFrozenColumns(col('title') || 2);
  // everything: Arial 10, one line per row, vertically centred
  sheet.getRange(1, 1, last, cols).setFontFamily('Arial').setFontSize(10).setVerticalAlignment('middle')
    .setWrapStrategy(SpreadsheetApp.WrapStrategy.CLIP);
  // header: like row 1 of "source"
  sheet.getRange(1, 1, 1, cols).setBackground('#f3f3f3').setFontWeight('normal').setHorizontalAlignment('center')
    .setWrapStrategy(SpreadsheetApp.WrapStrategy.WRAP).setBorder(false, false, true, false, false, false, '#b7b7b7', SpreadsheetApp.BorderStyle.SOLID);
  sheet.setRowHeight(1, 40);
  if (count) sheet.setRowHeights(2, count, 21);
  header.forEach(function (name, i) { if (WIDTHS_[name]) sheet.setColumnWidth(i + 1, WIDTHS_[name]); });

  if (!count) return;
  // the id column: light orange, like in "source"
  if (col('id')) sheet.getRange(2, col('id'), count, 1).setBackground('#fce5cd').setHorizontalAlignment('left');
  // centred short columns
  ['status', 'release date', 'added', 'engine', 'platforms', 'playtime', 'pictures'].forEach(function (name) {
    if (col(name)) sheet.getRange(2, col(name), count, 1).setHorizontalAlignment('center');
  });
  // links: blue and clickable
  ['page', 'website', 'cover picture'].forEach(function (name) {
    const c = col(name);
    if (!c) return;
    const range = sheet.getRange(2, c, count, 1);
    const values = range.getValues();
    range.setRichTextValues(values.map(function (r) {
      const url = String(r[0] || '');
      const label = name === 'page' && url ? 'open' : url;
      const b = SpreadsheetApp.newRichTextValue().setText(label);
      return [/^https?:\/\//.test(url) ? b.setLinkUrl(url).build() : b.build()];
    }));
  });
  // columns with several links (downloads, videos): "Windows 1.0 · Linux 1.0" on one line, each part clickable
  Object.keys(links).forEach(function (name) {
    const c = col(name);
    const perRow = links[name];
    if (!c || !Array.isArray(perRow) || perRow.length !== count) return;
    sheet.getRange(2, c, count, 1).setRichTextValues(perRow.map(function (list) {
      const parts = (list || []).filter(function (l) { return l && l[0]; });
      const text = parts.map(function (l) { return String(l[0]); }).join(' · ');
      const b = SpreadsheetApp.newRichTextValue().setText(text);
      let at = 0;
      parts.forEach(function (l) {
        const label = String(l[0]);
        if (/^https?:\/\//.test(String(l[1] || ''))) b.setLinkUrl(at, at + label.length, String(l[1]));
        at += label.length + 3; // ' · '
      });
      return [b.build()];
    }));
  });
  // dropdown chips: copied from the same column in CHIPS_FROM_TAB, colours and all
  const chipped = copyChips_(sheet, header, count);
  // coloured status and platform cells, for the columns that didn't get real chips
  const rules = [];
  const chip = function (range, list, exact) {
    if (chipped.indexOf(range.getColumn()) !== -1) return;
    list.forEach(function (c) {
      const r = SpreadsheetApp.newConditionalFormatRule().setBackground(c[1]).setFontColor(c[2]).setRanges([range]);
      rules.push((exact ? r.whenTextEqualTo(c[0]) : r.whenTextStartsWith(c[0])).build());
    });
  };
  if (col('status')) chip(sheet.getRange(2, col('status'), count, 1), STATUS_COLORS_, true);
  if (col('platforms')) chip(sheet.getRange(2, col('platforms'), count, 1), PLATFORM_COLORS_, false);
  // warnings in red text
  if (col('warnings')) {
    rules.push(SpreadsheetApp.newConditionalFormatRule().whenCellNotEmpty().setFontColor('#b80000')
      .setRanges([sheet.getRange(2, col('warnings'), count, 1)]).build());
  }
  sheet.setConditionalFormatRules(rules);
  // a light line between the rows, like the grid in "source"
  body.setBorder(null, null, null, null, null, true, '#e0e0e0', SpreadsheetApp.BorderStyle.SOLID);
  // filters on the header row (sorting/filtering in the tab itself)
  if (sheet.getFilter()) sheet.getFilter().remove();
  sheet.getRange(1, 1, last, cols).createFilter();
}

/**
 * The tab "mods" on top of format_(): every row one line high (long texts
 * don't make rows taller), the rows of one mod in the same band of colour,
 * the repeated mod info in grey after its first row, clickable links,
 * dropdowns and coloured status / age restriction.
 */
function formatMods_(sheet, header, rows) {
  const count = rows.length;
  if (!count) return;
  const cols = header.length;
  const col = function (name) { return header.indexOf(name) + 1; };
  const all = sheet.getRange(2, 1, count, cols);
  all.setWrapStrategy(SpreadsheetApp.WrapStrategy.CLIP).setVerticalAlignment('middle');
  sheet.setRowHeights(2, count, 21);
  // a band per mod; the mod info repeated in its other rows is grey; the name bold in its first row
  const bg = [], fc = [], fw = [];
  let band = false, prev = null;
  rows.forEach(function (r) {
    const first = String(r[0]) !== String(prev);
    if (first) band = !band;
    prev = r[0];
    bg.push(header.map(function (h) { return h === 'id' ? (band ? '#fce5cd' : '#f9dcbf') : (band ? '#ffffff' : '#f3f6fc'); }));
    fc.push(header.map(function (h) { return !first && MODS_SHARED.indexOf(h) !== -1 ? '#9aa0a6' : '#202124'; }));
    fw.push(header.map(function (h) { return first && h === 'name' ? 'bold' : 'normal'; }));
  });
  all.setBackgrounds(bg).setFontColors(fc).setFontWeights(fw);
  // links: clickable
  ['download link', 'mod page'].forEach(function (name) {
    const c = col(name);
    if (!c) return;
    const range = sheet.getRange(2, c, count, 1);
    range.setRichTextValues(range.getValues().map(function (r) {
      const url = String(r[0] || '');
      const b = SpreadsheetApp.newRichTextValue().setText(url);
      return [/^https?:\/\//.test(url) ? b.setLinkUrl(url).build() : b.build()];
    }));
  });
  // dropdowns: the same chips as in "source" where it has that column (status, age restriction, distributing,
  // characters), else a plain list; "platform" is plain text (several, comma between)
  const chipped = copyChips_(sheet, header, count, MODS_CHIPS);
  Object.keys(MODS_LISTS).forEach(function (name) {
    const c = col(name);
    if (!c || chipped.indexOf(c) !== -1) return;
    const rule = SpreadsheetApp.newDataValidation().requireValueInList(MODS_LISTS[name], true).setAllowInvalid(true).build();
    sheet.getRange(2, c, count, 1).setDataValidation(rule);
  });
  // colours: status like the chips in "source", NSFW in red
  const rules = sheet.getConditionalFormatRules();
  const paint = function (name, text, back, fore) {
    const c = col(name);
    if (!c || chipped.indexOf(c) !== -1) return; // chips have their own colours
    rules.push(SpreadsheetApp.newConditionalFormatRule().whenTextEqualTo(text).setBackground(back).setFontColor(fore)
      .setRanges([sheet.getRange(2, c, count, 1)]).build());
  };
  paint('status', 'released', '#d4edbc', '#11734b');
  paint('status', 'beta', '#fde7c2', '#7a4a00');
  paint('status', 'demo', '#fde7c2', '#7a4a00');
  paint('status', 'concept', '#d4e9fd', '#0b4a8b');
  paint('status', 'discontinued', '#3d3d3d', '#ffffff');
  paint('age restriction', 'NSFW', '#f4c7c3', '#b80000');
  paint('age restriction', 'SFW', '#e6f4ea', '#137333');
  paint('hidden', 'yes', '#e8eaed', '#5f6368');
  sheet.setConditionalFormatRules(rules);
  ['id', 'version', 'type', 'status', 'game version', 'age restriction', 'distributing', 'release date', 'added', 'hidden'].forEach(function (name) {
    if (col(name)) sheet.getRange(2, col(name), count, 1).setHorizontalAlignment('center');
  });
}

/**
 * Apps Script can't make dropdown chips with colours from scratch, but it can
 * copy a column's dropdown (the chip style, the colour per option and "allow
 * multiple selections") from another tab. For each CHIP_COLUMNS header found in
 * both tabs, the dropdown of the first data row in CHIPS_FROM_TAB is copied to
 * every row here. Returns the column numbers that got chips.
 */
function copyChips_(sheet, header, count, columns) {
  const done = [];
  if (!count) return done;
  const src = SpreadsheetApp.getActiveSpreadsheet().getSheetByName(CHIPS_FROM_TAB);
  if (!src || src.getLastRow() < 2) return done;
  const srcHeader = src.getRange(1, 1, 1, src.getLastColumn()).getValues()[0]
    .map(function (h) { return String(h).trim().toLowerCase(); });
  (columns || CHIP_COLUMNS).forEach(function (name) {
    const here = header.indexOf(name) + 1;
    const there = srcHeader.indexOf(name) + 1;
    if (!here || !there) return;
    // the first row below the header that has a dropdown
    let cell = null;
    const rules = src.getRange(2, there, Math.min(src.getLastRow() - 1, 50), 1).getDataValidations();
    for (let i = 0; i < rules.length; i++) if (rules[i][0]) { cell = src.getRange(i + 2, there); break; }
    if (!cell) return;
    try {
      cell.copyTo(sheet.getRange(2, here, count, 1), SpreadsheetApp.CopyPasteType.PASTE_DATA_VALIDATION, false);
      done.push(here);
    } catch (err) {
      // not copyable: the coloured text below is used instead
    }
  });
  return done;
}

/* ---------- the "source" tab ---------- */

function sourceSheet_() {
  return SpreadsheetApp.getActiveSpreadsheet().getSheetByName(SOURCE_TAB);
}

/** Per column of "source": its name (the label under the header, else the header), lowercase. */
function columnNames_(sheet) {
  const cols = sheet.getLastColumn();
  const top = sheet.getRange(HEADER_ROW, 1, 1, cols).getValues()[0];
  const under = LABEL_ROW ? sheet.getRange(LABEL_ROW, 1, 1, cols).getValues()[0] : [];
  const names = [];
  for (let c = 0; c < cols; c++) {
    // lowercase, and a line break or double space inside a header counts as one space ("Genre or\nTags")
    const label = String(under[c] === undefined || under[c] === null ? '' : under[c]).replace(/\s+/g, ' ').trim().toLowerCase();
    const head = String(top[c] || '').replace(/\s+/g, ' ').trim().toLowerCase();
    // the name the sync knows (header or the label under it, like "common tags" with a note under it);
    // otherwise the label, else the header
    if (label !== '' && SYNC_COLUMNS.indexOf(label) !== -1) names.push(label);
    else if (head !== '' && SYNC_COLUMNS.indexOf(head) !== -1) names.push(head);
    else names.push(label !== '' ? label : head);
  }
  return names;
}

/** A cell as text for the site: dates as 2024-05-31, whole numbers without decimals. */
function cellText_(v, tz) {
  if (v instanceof Date) return Utilities.formatDate(v, tz, 'yyyy-MM-dd');
  if (typeof v === 'number' && Math.floor(v) === v) return String(v);
  return String(v === null || v === undefined ? '' : v);
}

function blank_(s) {
  s = String(s).trim();
  return s === '' || s === '?' || s === '~';
}

/** The same game name: also with other punctuation or case ("Home: Equestria" = "home equestria"), like the site */
function sameName_(a, b) {
  const n = function (s) { return String(s).toLowerCase().replace(/[\[\](){}:;,.!?'"“”‘’\-–—_&+\/\\|#~*]+/g, ' ').replace(/\s+/g, ' ').trim(); };
  return n(a) !== '' && n(a) === n(b);
}

function same_(a, b) {
  const n = function (s) { return String(s).replace(/\s+/g, ' ').trim().toLowerCase(); };
  return n(a) === n(b);
}

/** The id the sheet gives the next new name (the highest id + 1). */
function nextId_() {
  const sheet = sourceSheet_();
  if (!sheet || sheet.getLastRow() < FIRST_ROW) return 0;
  const idCol = columnNames_(sheet).indexOf('id') + 1;
  if (!idCol) return 0;
  const ids = sheet.getRange(FIRST_ROW, idCol, sheet.getLastRow() - FIRST_ROW + 1, 1).getValues();
  let max = -1;
  ids.forEach(function (r) { if (typeof r[0] === 'number' && r[0] > max) max = r[0]; });
  return max + 1;
}

/** Every game of "source" with all its rows, for "Add them to the site" in the admin. */
function exportGames_() {
  const sheet = sourceSheet_();
  if (!sheet) return { ok: false, error: 'there is no tab "' + SOURCE_TAB + '"' };
  const tz = SpreadsheetApp.getActiveSpreadsheet().getSpreadsheetTimeZone();
  const names = columnNames_(sheet);
  const idCol = names.indexOf('id');
  if (idCol === -1) return { ok: false, error: 'no "id" column in "' + SOURCE_TAB + '"' };
  const lastRow = sheet.getLastRow();
  if (lastRow < FIRST_ROW) return { ok: true, games: [], nextId: 0 };
  const all = sheet.getRange(FIRST_ROW, 1, lastRow - FIRST_ROW + 1, names.length).getValues();
  const games = {};
  const order = [];
  all.forEach(function (line, i) {
    const id = cellText_(line[idCol], tz).trim();
    if (id === '') return;
    const values = {};
    names.forEach(function (n, c) { if (n && (SYNC_COLUMNS.indexOf(n) !== -1 || n === 'additional information' || n === RECOMMENDED_COLUMN)) values[n] = cellText_(line[c], tz); });
    if (!games[id]) { games[id] = { id: id, rows: [] }; order.push(id); }
    games[id].rows.push({ row: FIRST_ROW + i, values: values }); // row: the sheet's row number (shown when comparing)
  });
  // columns: every column name as the script reads it (so the site can say which one it can't find)
  return { ok: true, games: order.map(function (id) { return games[id]; }), nextId: nextId_(), columns: names };
}

/* ---------- sheet -> site ---------- */

/**
 * Run this once (pick it at the top, click Run), and again after updating this script:
 * from then on edits in "source" go to the site, SEND_AFTER_MINUTES after the last edit of that game.
 */
function installEditTrigger() {
  const ss = SpreadsheetApp.getActiveSpreadsheet();
  ScriptApp.getProjectTriggers().forEach(function (t) {
    const f = t.getHandlerFunction();
    if (f === 'onSheetEdit' || f === 'sendWaitingEdits') ScriptApp.deleteTrigger(t);
  });
  ScriptApp.newTrigger('onSheetEdit').forSpreadsheet(ss).onEdit().create();
  ScriptApp.newTrigger('sendWaitingEdits').timeBased().everyMinutes(1).create();
  ss.toast('Edits in the "' + SOURCE_TAB + '" tab now go to ' + SITE_URL + ', ' + SEND_AFTER_MINUTES + ' minutes after the last edit of a game.', 'Pony Games', 8);
}

/** Pick this at the top and click Run to throw away the edits that wait to go to the site (they are never sent). */
function cancelWaitingEdits() {
  const props = PropertiesService.getDocumentProperties();
  const keys = Object.keys(props.getProperties()).filter(function (k) { return k.indexOf('wait:') === 0; });
  keys.forEach(function (k) { props.deleteProperty(k); });
  SpreadsheetApp.getActiveSpreadsheet().toast('Cancelled ' + keys.length + ' waiting edit(s): they won\'t go to the site.', 'Pony Games', 8);
}

/** Pick this at the top and click Run to send the waiting edits right away (without waiting). */
function sendWaitingEditsNow() {
  sendWaitingEdits(true);
}

/** The installed edit trigger: sends every game with an edited row to the site. */
function onSheetEdit(e) {
  if (!e || !e.range) return;
  const sheet = e.range.getSheet();
  if (sheet.getName() === MODS_TAB) return onModsEdit_(e);
  if (sheet.getName() !== SOURCE_TAB) return;
  const first = Math.max(e.range.getRow(), FIRST_ROW);
  const last = e.range.getLastRow();
  if (last < first) return;
  const names = columnNames_(sheet);
  const idCol = names.indexOf('id');
  if (idCol === -1) return;
  // the edited columns that the site uses
  const edited = [];
  for (let c = e.range.getColumn(); c <= e.range.getLastColumn(); c++) {
    const name = names[c - 1];
    if (name && name !== 'id' && SYNC_COLUMNS.indexOf(name) !== -1 && edited.indexOf(name) === -1) edited.push(name);
  }
  const shared = [];
  for (let c = e.range.getColumn(); c <= e.range.getLastColumn(); c++) {
    if (SHARED_COLUMNS.indexOf(names[c - 1]) !== -1) shared.push(c);
  }
  if (!edited.length && !shared.length) return;

  // a new name in one row: the other rows of that game (the same old name) get it too,
  // so the game keeps its id (ids come from the order of the names)
  const nameColNo = names.indexOf("name's") + 1;
  const single = e.range.getNumRows() === 1 && e.range.getNumColumns() === 1;
  let renamedFrom = null;
  if (single && e.range.getColumn() === nameColNo && e.oldValue !== undefined) {
    const was = String(e.oldValue).trim();
    const now = String(e.range.getValue()).trim();
    if (was !== '' && now !== '' && was.toLowerCase() !== now.toLowerCase()) {
      renamedFrom = was;
      const col = sheet.getRange(FIRST_ROW, nameColNo, Math.max(sheet.getLastRow() - FIRST_ROW + 1, 1), 1).getValues();
      col.forEach(function (r, i) {
        const row = FIRST_ROW + i;
        if (row !== e.range.getRow() && String(r[0]).trim().toLowerCase() === was.toLowerCase()) sheet.getRange(row, nameColNo).setValue(now);
      });
    }
  }

  SpreadsheetApp.flush(); // the id formulas of new rows
  const tz = SpreadsheetApp.getActiveSpreadsheet().getSpreadsheetTimeZone();
  const lastRow = sheet.getLastRow();
  const all = sheet.getRange(1, 1, lastRow, names.length).getValues();
  copySharedCells_(sheet, e.range, names, all, idCol, first, last, tz);
  // empty cells of these games get the value of their newest build that has one
  const touched = {};
  for (let row = first; row <= last; row++) { const id = cellText_(all[row - 1][idCol], tz).trim(); if (id !== '') touched[id] = true; }
  fillEmptyCells_(sheet, names, all, null, idCol, Object.keys(touched), tz);
  if (!edited.length) return; // only a column the site doesn't use (copied to the other rows above)

  // not sent right away: it waits until nobody edited this game for SEND_AFTER_MINUTES
  // (sendWaitingEdits, every minute). Waiting per name, not per id or row: inserting rows
  // moves rows and ids, a name stays the name.
  const nameCol = nameColNo - 1;
  const props = PropertiesService.getDocumentProperties();
  const lock = LockService.getDocumentLock();
  lock.waitLock(20000);
  try {
    const byName = {};
    for (let row = first; row <= last; row++) {
      const name = cellText_(all[row - 1][nameCol], tz).trim();
      const key = 'wait:' + (name === '' ? '#row' + row : name.toLowerCase());
      if (!byName[key]) byName[key] = { name: name, rows: [] };
      byName[key].rows.push(row);
    }
    Object.keys(byName).forEach(function (key) {
      let w = {};
      try { w = JSON.parse(props.getProperty(key) || '{}'); } catch (err) { w = {}; }
      w.name = byName[key].name;
      w.rows = (w.rows || []).concat(byName[key].rows).filter(function (r, i, a) { return a.indexOf(r) === i; }).slice(-300);
      w.edited = (w.edited || []).concat(edited).filter(function (c, i, a) { return a.indexOf(c) === i; });
      w.col = Math.min(w.col || e.range.getColumn(), e.range.getColumn());
      w.lastCol = Math.max(w.lastCol || 0, e.range.getLastColumn());
      if (renamedFrom !== null) w.oldName = renamedFrom;
      try { if (e.user && e.user.getEmail()) w.who = e.user.getEmail(); } catch (err) { /* not shared */ }
      w.at = Date.now();
      props.setProperty(key, JSON.stringify(w));
    });
  } finally {
    lock.releaseLock();
  }
}

/**
 * Every minute (installEditTrigger): the games in "source" nobody edited for
 * SEND_AFTER_MINUTES go to the site, with all their rows as they are now.
 * $now true: everything waiting, right away.
 */
function sendWaitingEdits(now) {
  now = now === true;
  const props = PropertiesService.getDocumentProperties();
  const lock = LockService.getDocumentLock();
  if (!lock.tryLock(1000)) return; // still busy with the previous minute
  try {
    const waiting = props.getProperties();
    const due = Object.keys(waiting).filter(function (k) {
      if (k.indexOf('wait:') !== 0) return false;
      let w;
      try { w = JSON.parse(waiting[k]); } catch (err) { props.deleteProperty(k); return false; }
      return now || Date.now() - (w.at || 0) >= SEND_AFTER_MINUTES * 60000;
    });
    if (!due.length) return;
    const ss = SpreadsheetApp.getActiveSpreadsheet();
    const sheet = ss.getSheetByName(SOURCE_TAB);
    if (!sheet) return;
    const names = columnNames_(sheet);
    const idCol = names.indexOf('id');
    const nameCol = names.indexOf("name's");
    if (idCol === -1 || nameCol === -1) return;
    const tz = ss.getSpreadsheetTimeZone();
    const lastRow = sheet.getLastRow();
    const all = sheet.getRange(1, 1, lastRow, names.length).getValues();
    const keep = [];
    names.forEach(function (n, c) { if (SYNC_COLUMNS.indexOf(n) !== -1) keep.push(c); });
    const rowValues = function (r) {
      const out = {};
      keep.forEach(function (c) { out[names[c]] = cellText_(all[r][c], tz); });
      return out;
    };
    const idOf = function (r) { return cellText_(all[r][idCol], tz).trim(); };
    const nameOf = function (r) { return cellText_(all[r][nameCol], tz).trim().toLowerCase(); };

    // per waiting name: its rows now (rows and ids may have moved since the edit)
    const games = {};
    const order = [];
    const notes = []; // [row, col, lastCol] of the edited cells, for the notes
    let edited = [];
    let who = '';
    due.forEach(function (k) {
      const w = JSON.parse(waiting[k]);
      props.deleteProperty(k);
      const name = String(w.name || '').trim().toLowerCase();
      if (name === '') return; // a row without a name: nothing for the site
      const rows = [];
      for (let r = FIRST_ROW - 1; r < lastRow; r++) if (nameOf(r) === name) rows.push(r + 1);
      if (!rows.length) return; // renamed or deleted meanwhile (the new name has its own entry)
      // the edited rows that still hold this name; else (rows moved) all its rows
      let editedRows = (w.rows || []).filter(function (r) { return rows.indexOf(r) !== -1; });
      if (!editedRows.length) editedRows = rows;
      const id = idOf(rows[0] - 1);
      const key = id === '' ? 'name:' + name : id;
      if (!games[key]) { games[key] = { id: id, rows: [] }; order.push(key); }
      rows.forEach(function (row) {
        const line = { row: row, edited: editedRows.indexOf(row) !== -1, values: rowValues(row - 1) };
        if (line.edited && w.oldName) line.oldName = w.oldName;
        games[key].rows.push(line);
        if (line.edited) notes.push([row, w.col || 1, w.lastCol || w.col || 1]);
      });
      edited = edited.concat(w.edited || []);
      if (w.who) who = w.who;
    });
    if (!order.length) return;
    edited = edited.filter(function (c, i, a) { return a.indexOf(c) === i; });

    const headers = {};
    if (setting_('SITE_LOGIN')) headers.Authorization = 'Basic ' + Utilities.base64Encode(setting_('SITE_LOGIN'));
    let res;
    try {
      const answer = UrlFetchApp.fetch(SITE_URL + '/api/sheet-sync.php', {
        method: 'post', contentType: 'application/json', headers: headers, muteHttpExceptions: true,
        payload: JSON.stringify({
          identity: identity_(), who: who, nextId: nextId_(), edited: edited,
          games: order.map(function (k) { return games[k]; }),
        }),
      });
      const text = answer.getContentText();
      try {
        res = JSON.parse(text);
      } catch (err) {
        // not the site's answer: a login, a Cloudflare check, a missing file, a PHP error…
        const title = (/<title>([^<]*)<\/title>/i.exec(text) || [])[1] || text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 120);
        const code = answer.getResponseCode();
        const hint = code === 401 ? ' (the site wants a login: Script properties -> SITE_LOGIN)'
          : code === 403 ? ' (blocked; Cloudflare? allow /api/sheet-sync.php)'
          : code === 404 ? ' (is api/sheet-sync.php uploaded, and SITE_URL right?)'
          : code >= 500 ? ' (an error on the server: see its PHP error log)' : '';
        res = { ok: false, error: 'the site answered HTTP ' + code + hint + ': ' + title };
      }
    } catch (err) {
      res = { ok: false, error: 'the site could not be reached (' + err + ')' };
    }
    // notes on the edited cells: why the site didn't take it, or cleared when it did
    // no notes in the sheet any more: what the site did (or refused) is in Admin -> Log on the site
    const note = function () {};
    if (!res || !res.ok) {
      notes.forEach(function (n) { note(n[0], 'not saved on the site: ' + ((res && res.error) || 'unknown error')); });
      return;
    }
    (res.results || []).forEach(function (r) {
      (r.rows || []).forEach(function (row) {
        if (r.error) note(row, 'not saved on the site: ' + r.error);
        else note(row, ''); // saved, or nothing to save: an old note goes
      });
    });
  } finally {
    lock.releaseLock();
  }
}

/**
 * An edit in the tab "mods": a mod's own info is copied to its other rows,
 * then all rows of the edited mods go to the site. A row with a name and no
 * id is a new mod: the site gives it an id, which is written in column A.
 */
function onModsEdit_(e) {
  const sheet = e.range.getSheet();
  const first = Math.max(e.range.getRow(), 2);
  const last = e.range.getLastRow();
  if (last < first) return;
  const lastCol = sheet.getLastColumn();
  const names = sheet.getRange(1, 1, 1, lastCol).getValues()[0].map(function (h) { return String(h).trim().toLowerCase(); });
  const idCol = names.indexOf('id');
  if (idCol === -1) return;
  const tz = SpreadsheetApp.getActiveSpreadsheet().getSpreadsheetTimeZone();
  const lastRow = sheet.getLastRow();
  const all = sheet.getRange(1, 1, lastRow, lastCol).getValues();
  const idOf = function (r) { return cellText_(all[r][idCol], tz).trim(); };

  // the mod's value of a per-download column edited in its first row: also in its rows that had the old value
  if (first === last && e.range.getColumn() === e.range.getLastColumn() && MODS_PER_DOWNLOAD.indexOf(names[e.range.getColumn() - 1]) !== -1 && e.oldValue !== undefined) {
    const c = e.range.getColumn();
    const id = idOf(first - 1);
    let firstRow = -1;
    for (let r = 1; r < lastRow; r++) if (idOf(r) === id) { firstRow = r; break; }
    if (id !== '' && firstRow === first - 1) {
      const v = all[first - 1][c - 1];
      for (let r = firstRow + 1; r < lastRow; r++) {
        if (idOf(r) !== id || cellText_(all[r][c - 1], tz) !== String(e.oldValue)) continue;
        sheet.getRange(r + 1, c).setValue(v);
        all[r][c - 1] = v;
      }
    }
  }
  // a mod's own info edited in one row: the same in its other rows
  for (let c = e.range.getColumn(); c <= e.range.getLastColumn(); c++) {
    if (MODS_SHARED.indexOf(names[c - 1]) === -1) continue;
    for (let row = first; row <= last; row++) {
      const id = idOf(row - 1);
      if (id === '') continue;
      const v = all[row - 1][c - 1];
      for (let r = 1; r < lastRow; r++) {
        if (r === row - 1 || idOf(r) !== id || String(all[r][c - 1]) === String(v)) continue;
        sheet.getRange(r + 1, c).setValue(v);
        all[r][c - 1] = v;
      }
    }
  }

  const values = function (r) {
    const out = {};
    names.forEach(function (n, c) { if (n) out[n] = cellText_(all[r][c], tz); });
    return out;
  };
  const mods = {};
  const order = [];
  for (let row = first; row <= last; row++) {
    const id = idOf(row - 1);
    const key = id === '' ? 'row' + row : id;
    if (!mods[key]) { mods[key] = { id: id, rows: [] }; order.push(key); }
    mods[key].rows.push({ row: row, edited: true, values: values(row - 1) });
  }
  for (let r = 1; r < lastRow; r++) {
    const id = idOf(r);
    if (id === '' || !mods[id] || (r + 1 >= first && r + 1 <= last)) continue;
    mods[id].rows.push({ row: r + 1, edited: false, values: values(r) });
  }

  let who = '';
  try { who = (e.user && e.user.getEmail()) || Session.getActiveUser().getEmail() || ''; } catch (err) { /* not shared */ }
  const headers = {};
  if (setting_('SITE_LOGIN')) headers.Authorization = 'Basic ' + Utilities.base64Encode(setting_('SITE_LOGIN'));
  let res;
  try {
    const answer = UrlFetchApp.fetch(SITE_URL + '/api/sheet-sync.php', {
      method: 'post', contentType: 'application/json', headers: headers, muteHttpExceptions: true,
      payload: JSON.stringify({ identity: identity_(), who: who, tab: MODS_TAB, mods: order.map(function (k) { return mods[k]; }) }),
    });
    try {
      res = JSON.parse(answer.getContentText());
    } catch (err) {
      res = { ok: false, error: 'the site answered HTTP ' + answer.getResponseCode() };
    }
  } catch (err) {
    res = { ok: false, error: 'the site could not be reached (' + err + ')' };
  }
  const note = function () {}; // no notes in the sheet any more (Admin -> Log on the site)
  if (!res || !res.ok) {
    for (let row = first; row <= last; row++) note(row, 'not saved on the site: ' + ((res && res.error) || 'unknown error'));
    SpreadsheetApp.getActiveSpreadsheet().toast((res && res.error) || 'unknown error', 'Pony Games: not saved', 10);
    return;
  }
  const added = [];
  (res.results || []).forEach(function (r) {
    (r.rows || []).forEach(function (row) {
      if (r.error) note(row, 'not saved on the site: ' + r.error);
      else if (!r.skipped) {
        note(row, '');
        // a new mod: its id from the site in column A
        if (r.new) sheet.getRange(row, idCol + 1).setValue(Number(r.id));
      }
    });
    if (r.new) added.push('#' + r.id);
    if (r.error) SpreadsheetApp.getActiveSpreadsheet().toast(r.error, 'Pony Games: not saved', 10);
  });
  if (added.length) SpreadsheetApp.getActiveSpreadsheet().toast('New mod on the site: ' + added.join(', '), 'Pony Games', 6);
}

/**
 * General info (SHARED_COLUMNS) edited in a row goes into the other rows of
 * that game (the same id) too. Formula cells are left alone. `all` is updated.
 */
function copySharedCells_(sheet, range, names, all, idCol, first, last, tz) {
  const cols = [];
  for (let c = range.getColumn(); c <= range.getLastColumn(); c++) {
    if (SHARED_COLUMNS.indexOf(names[c - 1]) !== -1) cols.push(c - 1);
  }
  if (!cols.length) return;
  const byId = {};
  for (let r = FIRST_ROW - 1; r < all.length; r++) {
    const id = cellText_(all[r][idCol], tz).trim();
    if (id !== '') (byId[id] = byId[id] || []).push(r);
  }
  const formulas = {};
  for (let row = first; row <= last; row++) {
    const id = cellText_(all[row - 1][idCol], tz).trim();
    if (id === '' || !byId[id]) continue;
    cols.forEach(function (c) {
      const v = all[row - 1][c];
      byId[id].forEach(function (r) {
        if (r + 1 >= first && r + 1 <= last) return; // an edited row itself
        if (cellText_(all[r][c], tz) === cellText_(v, tz)) return;
        const key = (r + 1) + ':' + (c + 1);
        if (formulas[key] === undefined) formulas[key] = sheet.getRange(r + 1, c + 1).getFormula();
        if (formulas[key]) return;
        sheet.getRange(r + 1, c + 1).setValue(v);
        all[r][c] = v;
      });
    });
  }
}

/**
 * In the rows of these games: an empty cell ("?" or blank) of a FILL_COLUMNS
 * column gets the value of the game's newest build (by "added to the sheet",
 * else the lowest row) that has one. Formula cells are left alone; `values` is updated.
 */
function fillEmptyCells_(sheet, names, values, formulas, idCol, ids, tz) {
  if (!ids.length) return 0;
  const want = {};
  ids.forEach(function (id) { want[String(id)] = []; });
  for (let r = FIRST_ROW - 1; r < values.length; r++) {
    const id = cellText_(values[r][idCol], tz).trim();
    if (want[id] && String(values[r][names.indexOf("name's")]).trim() !== '') want[id].push(r);
  }
  const addedCol = names.indexOf('added to the sheet');
  let n = 0;
  Object.keys(want).forEach(function (id) {
    const rows = want[id];
    if (rows.length < 2) return;
    // newest build first
    const newest = rows.slice().sort(function (a, b) {
      const da = addedCol === -1 ? '' : cellText_(values[a][addedCol], tz);
      const db = addedCol === -1 ? '' : cellText_(values[b][addedCol], tz);
      return da === db ? b - a : (da < db ? 1 : -1);
    });
    FILL_COLUMNS.forEach(function (name) {
      const c = names.indexOf(name);
      if (c === -1) return;
      const from = newest.filter(function (r) { return !blank_(cellText_(values[r][c], tz)); })[0];
      if (from === undefined) return;
      rows.forEach(function (r) {
        if (!blank_(cellText_(values[r][c], tz))) return;
        const isFormula = formulas ? formulas[r] && formulas[r][c] : sheet.getRange(r + 1, c + 1).getFormula();
        if (isFormula) return;
        sheet.getRange(r + 1, c + 1).setValue(values[from][c]);
        values[r][c] = values[from][c];
        n++;
      });
    });
  });
  return n;
}

/* ---------- site -> sheet ---------- */

/**
 * A value for a dropdown cell: the dropdown's own spelling; a value the dropdown doesn't have
 * (a platform like "test") becomes "?" when the dropdown has that, else it isn't written (null).
 * No dropdown: the value as it is.
 */
function dropdownValue_(o, v) {
  if (!o || !Object.keys(o).length) return v;
  const k = String(v).trim().toLowerCase();
  if (o[k] !== undefined) return o[k];
  return o['?'] !== undefined ? o['?'] : null;
}

/** The options of a dropdown column (from its first game row), lowercase -> as written. */
function options_(sheet, col) {
  const out = {};
  try {
    const rule = sheet.getRange(FIRST_ROW, col).getDataValidation();
    if (!rule) return out;
    const type = rule.getCriteriaType();
    let list = [];
    if (type === SpreadsheetApp.DataValidationCriteria.VALUE_IN_LIST) list = rule.getCriteriaValues()[0] || [];
    else if (type === SpreadsheetApp.DataValidationCriteria.VALUE_IN_RANGE) {
      list = rule.getCriteriaValues()[0].getValues().map(function (r) { return r[0]; });
    }
    list.forEach(function (v) { v = String(v).trim(); if (v) out[v.toLowerCase()] = v; });
  } catch (err) { /* no dropdown */ }
  return out;
}

function listOf_(s) {
  return String(s).split(',').map(function (x) { return x.trim(); }).filter(function (x) { return x !== ''; });
}

/** What a cell becomes for one change, or null to leave it. */
function newCell_(cur, ch, opts, col) {
  const pick = function (v) { return opts[String(v).toLowerCase()] || v; };
  if (ch.mode === 'list') {
    let list = blank_(cur) ? [] : listOf_(cur);
    const before = list.join(', ');
    const low = function (l) { return l.map(function (x) { return x.toLowerCase(); }); };
    list = list.filter(function (x) { return low(ch.remove || []).indexOf(x.toLowerCase()) === -1; });
    (ch.add || []).forEach(function (x) { if (low(list).indexOf(x.toLowerCase()) === -1) list.push(pick(x)); });
    const after = list.length ? list.join(', ') : (blank_(cur) ? cur : '?');
    return after === before || (blank_(cur) && !list.length) ? null : after;
  }
  if (ch.mode === 'fill') {
    // status, engine, release date, playtime: the site has them from all builds together, so only empty cells
    return blank_(cur) && !blank_(ch['new']) ? pick(ch['new']) : null;
  }
  if (ch.mode === 'status') {
    const group = STATUS_GROUP[String(cur).trim().toLowerCase()];
    if (group === ch['new']) return null;
    return (blank_(cur) || group === ch.old) ? pick(ch.value) : null;
  }
  // replace: only where it still says the old value, or nothing (general info: in every row)
  if (SHARED_COLUMNS.indexOf(col) === -1 && !(blank_(cur) || same_(cur, ch.old))) return null;
  let v = ch['new'];
  if (v === '') v = col === 'short description or pitch' ? '' : '?';
  if (same_(cur, v)) return null;
  return pick(v);
}

/**
 * A version's own details from the site (status, release date, age restriction, creators):
 * [column, value] pairs, only the filled ones. Creators: each name in the list's own spelling.
 */
// columns with a list (comma between): each value in the dropdown's own spelling
const LIST_COLUMNS = ['creator(s) \\ publisher', 'common tags', 'characters', 'languages'];
const VERSION_META = [['status', 'status'], ['release', 'release date'], ['age', 'age restriction'], ['author', 'creator(s) \\ publisher']];
function versionMeta_(b) {
  const out = VERSION_META.filter(function (m) { return b[m[0]] !== undefined && b[m[0]] !== null && b[m[0]] !== ''; })
    .map(function (m) { return [m[1], String(b[m[0]])]; });
  // b.x: the rest of the row as the site has it, column => value (type, source link, engine, languages…)
  Object.keys(b.x || {}).forEach(function (col) {
    if (b.x[col] !== undefined && b.x[col] !== null && b.x[col] !== '') out.push([col, String(b.x[col])]);
  });
  return out;
}
/** A creators list for a cell with a dropdown (chips): each name as the list spells it */
function listValue_(o, v) {
  return listOf_(v).map(function (x) { return o[x.toLowerCase()] || x; }).join(', ');
}

/**
 * "last uploaded id's" on the "backend" tab (the number under that label): the formulas of "mare.by",
 * Scrogne, Zana and Windows Logic only show a build's links up to it. Raised to n when it's lower
 * (never lowered; never over a formula). Returns the new number, or 0 when nothing changed.
 */
function raiseLastUploaded_(n) {
  const back = SpreadsheetApp.getActiveSpreadsheet().getSheetByName('backend');
  if (!back) return 0;
  const rows = Math.min(back.getLastRow(), 30);
  const cols = Math.min(back.getLastColumn(), 20);
  if (rows < 2 || cols < 1) return 0;
  const vals = back.getRange(1, 1, rows, cols).getValues();
  for (let r = 0; r < rows - 1; r++) {
    for (let c = 0; c < cols; c++) {
      if (!/^last uploaded id/i.test(String(vals[r][c]).trim())) continue;
      const cell = back.getRange(r + 2, c + 1);
      if (cell.getFormula()) return 0;
      const cur = Number(cell.getValue()) || 0;
      if (cur >= n) return 0;
      cell.setValue(n);
      return n;
    }
  }
  return 0;
}

/** A value as it goes into a cell: dates as dates, text that looks like a formula as text. */
function cellValue_(v, col) {
  if (DATE_COLUMNS.indexOf(col) !== -1) {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(v));
    if (m) return new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
  }
  if (typeof v === 'string' && /^[=+\-@]/.test(v)) return "'" + v;
  return v;
}

/**
 * Single cells chosen in the site's sync tool (Admin → Compare with the sheet):
 * body: {cells: [{row, id, column, value, expect}]}. A cell is only written when
 * its row still has that id and the cell still holds "expect" (what the site
 * showed), so nothing changed meanwhile is overwritten. Formula cells never.
 */
function setCells_(body) {
  const lock = LockService.getScriptLock();
  lock.waitLock(30000);
  try {
    const sheet = sourceSheet_();
    if (!sheet) return { ok: false, error: 'there is no tab "' + SOURCE_TAB + '"' };
    const tz = SpreadsheetApp.getActiveSpreadsheet().getSpreadsheetTimeZone();
    const names = columnNames_(sheet);
    const idCol = names.indexOf('id');
    const results = [];
    (body.cells || []).forEach(function (c) {
      const row = Number(c.row);
      const col = names.indexOf(String(c.column || '').toLowerCase());
      const out = { row: row, column: c.column, id: c.id };
      if (!(row >= FIRST_ROW) || row > sheet.getLastRow()) { out.error = 'row ' + row + ' is not there'; results.push(out); return; }
      if (col === -1) { out.error = 'no column "' + c.column + '"'; results.push(out); return; }
      const idNow = cellText_(sheet.getRange(row, idCol + 1).getValue(), tz).trim();
      if (String(c.id) !== idNow) { out.error = 'row ' + row + ' is game ' + (idNow || '(none)') + ' now, not ' + c.id + ' (rows moved?)'; results.push(out); return; }
      const cell = sheet.getRange(row, col + 1);
      if (cell.getFormula()) { out.error = 'a formula cell'; results.push(out); return; }
      const now = cellText_(cell.getValue(), tz);
      if (c.expect !== undefined && c.expect !== null && !same_(now, c.expect)) { out.error = 'changed meanwhile (now: ' + now + ')'; results.push(out); return; }
      const o = options_(sheet, col + 1);
      const v = o[String(c.value).trim().toLowerCase()] || c.value; // the dropdown's own spelling
      cell.setValue(cellValue_(v, String(c.column).toLowerCase()));
      out.written = true;
      results.push(out);
    });
    return { ok: true, results: results };
  } finally {
    lock.releaseLock();
  }
}

/** body: {changes: [{id, title, set: {column: change}}], adds: [{id, values: {column: value}}], deletes: [{id, title}]} */
function applyChanges_(body) {
  const lock = LockService.getScriptLock();
  lock.waitLock(30000);
  try {
    const sheet = sourceSheet_();
    if (!sheet) return { ok: false, error: 'there is no tab "' + SOURCE_TAB + '"' };
    const tz = SpreadsheetApp.getActiveSpreadsheet().getSpreadsheetTimeZone();
    const names = columnNames_(sheet);
    const col = function (name) { return names.indexOf(name); };
    const idCol = col('id');
    const nameCol = col("name's");
    if (idCol === -1 || nameCol === -1) return { ok: false, error: 'no "id" or "name\'s" column in "' + SOURCE_TAB + '"' };
    const lastRow = sheet.getLastRow();
    const range = sheet.getRange(1, 1, lastRow, names.length);
    const values = range.getValues();
    const formulas = range.getFormulas();
    const rowsOf = {};
    let lastNamed = FIRST_ROW - 1;
    for (let r = FIRST_ROW - 1; r < lastRow; r++) {
      const id = cellText_(values[r][idCol], tz).trim();
      if (id !== '') (rowsOf[id] = rowsOf[id] || []).push(r);
      if (String(values[r][nameCol]).trim() !== '') lastNamed = r + 1;
    }
    const optCache = {};
    const opts = function (c) { return optCache[c] || (optCache[c] = options_(sheet, c + 1)); };
    const results = [];
    const toDelete = []; // rows of builds taken off the site (1-based)
    const newBuildRows = []; // new builds of a game: a row right below that game's rows (inserted at the end)
    const kC_ = function (r) { const c = col('archive build id'); return c === -1 ? '' : cellText_(values[r][c], tz).trim(); };

    (body.changes || []).forEach(function (change) {
      const id = String(change.id);
      // only the rows that still have the name the site had (so moved ids can't do harm)
      const rows = (rowsOf[id] || []).filter(function (r) { return sameName_(values[r][nameCol], change.title); });
      if (!rows.length && !rowsOf[id] && change.add) {
        // not in the sheet yet (a draft of a submission, or a send that failed): added as a new game, unless
        // a game with that name is in the sheet already (under another id)
        const elsewhere = values.some(function (v, r) { return r >= FIRST_ROW - 1 && sameName_(v[nameCol], change.title); });
        if (!elsewhere) {
          body.adds = (body.adds || []).concat([change.add]);
          results.push({ id: id, note: 'not in the sheet yet: added as a new game' });
          return;
        }
      }
      if (!rows.length) {
        results.push({ id: id, error: (rowsOf[id] ? 'the rows with id ' + id + ' have another name than "' + change.title + '" (did the ids move?)' : 'no rows with id ' + id) + '; not written' });
        return;
      }
      let written = 0;
      const missing = [];
      Object.keys(change.set || {}).forEach(function (name) {
        if (name === '_builds') {
          written += writeBuilds_(change.set[name].builds || [], rows, id);
          return;
        }
        const c = col(name);
        if (c === -1) { missing.push(name); return; }
        rows.forEach(function (r) {
          if (formulas[r][c]) return; // never over a formula
          const v = newCell_(cellText_(values[r][c], tz), change.set[name], opts(c), name);
          if (v === null) return;
          sheet.getRange(r + 1, c + 1).setValue(cellValue_(v, name));
          values[r][c] = v; // a later change in the same column sees it
          written++;
        });
      });
      results.push(missing.length ? { id: id, written: written, error: 'no column ' + missing.join(', ') } : { id: id, written: written });
    });

    /**
     * Builds added or changed on the site: the row with that archive build id
     * (or the old one, or a row of the game without a build id and the same
     * version) gets the version, platform and build id; else a new row below
     * the last game, with the game's general info copied from one of its rows.
     */
    function writeBuilds_(builds, rows, id) {
      const kC = col('archive build id'), vC = col('version'), pC = col('platform'), tC = col('telegram');
      if (kC === -1) return 0; // no build id column
      let n = 0;
      const put = function (r, c, v) {
        if (c === -1 || formulas[r][c] || v === undefined || v === null || v === '') return;
        if (cellText_(values[r][c], tz) === String(v)) return;
        const o = opts(c);
        const val = LIST_COLUMNS.indexOf(names[c]) !== -1 ? listValue_(o, v) : dropdownValue_(o, v);
        if (val === null) return;
        sheet.getRange(r + 1, c + 1).setValue(cellValue_(val, names[c]));
        values[r][c] = val;
        n++;
      };
      const lC = col('source link');
      const putMeta = function (r, b) {
        versionMeta_(b).forEach(function (m) { put(r, col(m[0]), m[1]); });
        // "recommended": the site's ★ ("yes" or empty); also emptied when the site takes it away
        const rc = col(RECOMMENDED_COLUMN);
        if (b.recommended !== undefined && rc !== -1 && !formulas[r][rc] && cellText_(values[r][rc], tz) !== String(b.recommended)) {
          sheet.getRange(r + 1, rc + 1).setValue(String(b.recommended));
          values[r][rc] = String(b.recommended);
          n++;
        }
      };
      // a row of the game without a version yet (no build id, no version): a new version goes in there first,
      // so the game's own row counts as a version (each such row only once)
      const filled = {};
      const emptyRow = function (link) {
        const k = function (x) { return cellText_(values[x][kC], tz).trim(); };
        const free = rows.filter(function (x) { return !filled[x] && blank_(k(x)) && (vC === -1 || blank_(cellText_(values[x][vC], tz))); });
        const same = lC === -1 || !link ? [] : free.filter(function (x) { return cellText_(values[x][lC], tz).trim() === String(link); });
        const r = same.length ? same[0] : free[0];
        if (r !== undefined) filled[r] = true;
        return r;
      };
      builds.forEach(function (b) {
        const k = function (r) { return cellText_(values[r][kC], tz).trim(); };
        if (!b.build && b.link) {
          // a download without an archive build (a link elsewhere): the row with that link in "source link"
          const kl = function (x) { return lC === -1 ? '' : cellText_(values[x][lC], tz).trim(); };
          // the row with that link (with the same link in more rows: the one with the old version)
          const byLink = function (link) {
            const all = rows.filter(function (x) { return blank_(k(x)) && kl(x) === String(link); });
            if (all.length > 1 && b.old_version !== undefined) {
              const same = all.filter(function (x) { return vC !== -1 && same_(values[x][vC], b.old_version); });
              if (same.length) return same[0];
            }
            return all[0];
          };
          let lr = b.edit || b.remove ? byLink(b.link) : undefined;
          if (lr === undefined && b.old_link) lr = byLink(b.old_link);
          // a new version: the game's row that has no version yet, if there is one
          if (lr === undefined && !b.edit && !b.remove) lr = emptyRow(b.link);
          // a changed download whose row isn't found (it was never in the sheet with its link): left alone
          if (lr === undefined && b.edit) { results.push({ id: id, note: 'no row with the link ' + (b.old_link || b.link) + ' for the changed download; not written' }); return; }
          if (b.remove) {
            if (lr === undefined) return;
            if (rows.length > 1) { toDelete.push(lr + 1); rows.splice(rows.indexOf(lr), 1); n++; }
            else [vC, pC, lC].forEach(function (c) {
              if (c === -1 || formulas[lr][c] || blank_(cellText_(values[lr][c], tz))) return;
              sheet.getRange(lr + 1, c + 1).setValue(''); values[lr][c] = ''; n++;
            });
            return;
          }
          if (lr === undefined) {
            let from = rows[0];
            let most = -1;
            rows.forEach(function (x) {
              const filled = values[x].filter(function (v) { return !blank_(cellText_(v, tz)); }).length;
              if (filled > most) { most = filled; from = x; }
            });
            newBuildRows.push({ after: Math.max.apply(null, rows) + 1, from: from, b: b, seq: newBuildRows.length });
            n++;
            return;
          }
          put(lr, vC, b.version);
          put(lr, pC, b.platform);
          put(lr, lC, b.link);
          putMeta(lr, b);
          return;
        }
        let r = rows.filter(function (x) { return k(x) === String(b.build); })[0];
        if (b.only) {
          // a build removed in the admin (or put back): only its row's type
          if (r !== undefined) put(r, col('type'), b.type);
          return;
        }
        if (b.remove) {
          // a build taken off the site: its row goes (deleted at the end, from the bottom up);
          // the game's last row stays, with only the build's own cells emptied
          if (r === undefined) return;
          if (rows.length > 1) {
            toDelete.push(r + 1);
            rows.splice(rows.indexOf(r), 1);
            n++;
          } else {
            [kC, vC, pC, tC, col('md5')].forEach(function (c) {
              if (c === -1 || formulas[r][c] || blank_(cellText_(values[r][c], tz))) return;
              sheet.getRange(r + 1, c + 1).setValue('');
              values[r][c] = '';
              n++;
            });
            // the type was that build's ("Build Broken" when it was removed first): the empty game row is a "Game" again
            const tyC = col('type');
            if (tyC !== -1 && !formulas[r][tyC] && /^build broken$/i.test(cellText_(values[r][tyC], tz).trim())) put(r, tyC, 'Game');
          }
          return;
        }
        if (r === undefined && b.old_build) r = rows.filter(function (x) { return k(x) === String(b.old_build); })[0];
        if (r === undefined) r = emptyRow(''); // a new build: the game's row without a version, if there is one
        if (r === undefined) {
          // a new row right below the game's last row (same name, so the same id; the ids below don't
          // move). Inserted at the end, from the bottom up, so the other row numbers stay right.
          let from = rows[0];
          let most = -1;
          rows.forEach(function (x) {
            const filled = values[x].filter(function (v) { return !blank_(cellText_(v, tz)); }).length;
            if (filled > most) { most = filled; from = x; }
          });
          newBuildRows.push({ after: Math.max.apply(null, rows) + 1, from: from, b: b, seq: newBuildRows.length });
          n++;
          return;
        }
        put(r, kC, Number(b.build));
        put(r, vC, b.version);
        put(r, pC, b.platform);
        // the row may be the game's last row, emptied when an earlier build was deleted for good: its type
        // ("Build Broken") was that build's, not this one's
        const tyC = col('type');
        if (tyC !== -1 && !formulas[r][tyC] && /^build broken$/i.test(cellText_(values[r][tyC], tz).trim())) put(r, tyC, 'Game');
        if (b.telegram && tC !== -1 && blank_(cellText_(values[r][tC], tz))) put(r, tC, b.telegram);
        if (b.md5) put(r, col('md5'), b.md5); // "Build Hash" (MD5) of a build uploaded in the admin
        putMeta(r, b);
      });
      return n;
    }
    const addedRows = [];
    // games deleted on the site: their rows stay (the ids would move), marked as deleted
    const typeCol = col('type');
    // may the type cell hold "Deleted from site"? (a dropdown that rejects other values would make
    // the whole write fail): only when there's no list, or the list has it
    const typeOpts = typeCol !== -1 ? opts(typeCol) : {};
    const canMark = typeCol !== -1 && (Object.keys(typeOpts).length === 0 || typeOpts[DELETED_TYPE.toLowerCase()] !== undefined);
    const deletedValue = typeOpts[DELETED_TYPE.toLowerCase()] || DELETED_TYPE;
    // a marker in "additional information" that everyone sees (also when the type dropdown can't
    // hold "Deleted from site"): "[Deleted from site 2026-12-19] " or "[Merged into #12 on the site, …] "
    const infoCol = col('additional information');
    const MARK = /^\[(Deleted from site|Merged into #\d+)[^\]]*\]\s*/;
    const setMark = function (r, mark) {
      if (infoCol === -1 || formulas[r][infoCol]) return false;
      const cur = cellText_(values[r][infoCol], tz);
      const rest = cur.replace(MARK, '');
      const v = mark ? mark + rest : rest;
      if (v === cur) return false;
      sheet.getRange(r + 1, infoCol + 1).setValue(v);
      values[r][infoCol] = v;
      if (mark) markColors_(sheet, infoCol);
      return true;
    };
    // the same game twice (a delete and a merge): one, with the merge
    const dels = {};
    (body.deletes || []).forEach(function (d) {
      const k = String(d.id);
      dels[k] = dels[k] ? Object.assign({}, dels[k], d, { merged_into: d.merged_into || dels[k].merged_into }) : d;
    });
    Object.keys(dels).map(function (k) { return dels[k]; }).forEach(function (del) {
      const id = String(del.id);
      const rows = (rowsOf[id] || []).filter(function (r) { return sameName_(values[r][nameCol], del.title); });
      if (!rows.length) { results.push({ id: id, error: 'no rows with id ' + id + ' and the name "' + del.title + '"; not marked' }); return; }
      const when = Utilities.formatDate(new Date(), tz, 'yyyy-MM-dd');
      let marked = 0;
      const mark = del.merged_into ? '[Merged into #' + del.merged_into + ' on the site, ' + when + '] ' : '[Deleted from site ' + when + '] ';
      rows.forEach(function (r) {
        if (setMark(r, mark)) marked++;
        const was = typeCol !== -1 ? cellText_(values[r][typeCol], tz) : '';
        if (same_(was, DELETED_TYPE)) return; // marked already
        if (canMark && !formulas[r][typeCol]) {
          try { sheet.getRange(r + 1, typeCol + 1).setValue(deletedValue); SpreadsheetApp.flush(); values[r][typeCol] = deletedValue; marked++; }
          catch (err) { /* not allowed after all: the note below still says it */ }
        }
        // the old type is kept (no note in the sheet), to put it back when the game comes back
        rememberType_(del.title, kC_(r), was);
      });
      results.push({ id: id, deleted: true, rows: rows.length, marked: marked, merged_into: del.merged_into,
        note: canMark ? undefined : 'the type dropdown has no "' + DELETED_TYPE + '": marked in "additional information" only' });
    });
    (body.adds || []).forEach(function (add) {
      const id = String(add.id);
      const title = String((add.values || {})["name's"] || '');
      const existing = (rowsOf[id] || []).filter(function (r) { return sameName_(values[r][nameCol], title); });
      if (existing.length) {
        // already there: a game that was deleted on the site and is back (a roll back): unmark its rows
        let back = 0;
        existing.forEach(function (r) {
          if (setMark(r, '')) back++; // the "[Deleted from site …]" marker goes
          if (typeCol !== -1 && !formulas[r][typeCol] && same_(values[r][typeCol], DELETED_TYPE)) {
            const type = rememberedType_(title, kC_(r)) || 'Game';
            try { sheet.getRange(r + 1, typeCol + 1).setValue(type); SpreadsheetApp.flush(); values[r][typeCol] = type; back++; } catch (err) { /* left as it is */ }
          }
        });
        forgetTypes_(title);
        results.push({ id: id, written: back, back: back > 0 });
        return;
      }
      // the id is a plain number in the sheet (no formula): the site's id goes in, unless another game has it
      if ((rowsOf[id] || []).length) {
        results.push({ id: id, error: 'id ' + id + ' is used by "' + cellText_(values[rowsOf[id][0]][nameCol], tz) + '" in the sheet; not added (the next free id there is ' + nextId_() + ')' });
        return;
      }
      const row = ++lastNamed; // the first free row below the last game
      if (row > sheet.getMaxRows()) sheet.insertRowsAfter(sheet.getMaxRows(), 1);
      const idCell = sheet.getRange(row, idCol + 1);
      if (!idCell.getFormula()) idCell.setValue(Number(id));
      (rowsOf[id] = rowsOf[id] || []).push(row - 1);
      Object.keys(add.values || {}).forEach(function (name) {
        const c = col(name);
        if (c === -1) return;
        const cell = sheet.getRange(row, c + 1);
        if (cell.getFormula()) return;
        let v = add.values[name];
        const o = opts(c);
        if (name === 'common tags' || name === 'characters' || name === 'creator(s) \\ publisher') {
          v = listOf_(v).map(function (x) { return o[x.toLowerCase()] || x; }).join(', ');
        } else if (o[String(v).toLowerCase()]) v = o[String(v).toLowerCase()];
        cell.setValue(cellValue_(v, name));
      });
      addedRows.push({ id: id, row: row });
      // its versions: the first in this row, every other one a row of its own below it (same name, same id)
      (add.builds || []).forEach(function (b, i) {
        try {
          let at = row;
          if (i > 0) {
            // a copy of the game's row (its values passed the dropdowns there; the id formula comes along),
            // then the version's own cells
            at = ++lastNamed;
            if (at > sheet.getMaxRows()) sheet.insertRowsAfter(sheet.getMaxRows(), 1);
            SpreadsheetApp.flush();
            sheet.getRange(row, 1, 1, names.length).copyTo(sheet.getRange(at, 1, 1, names.length));
            sheet.getRange(at, 1, 1, names.length).clearNote();
            ['archive build id', 'version', 'platform', 'telegram', 'md5', RECOMMENDED_COLUMN].forEach(function (name) {
              const c = col(name);
              if (c !== -1 && !sheet.getRange(at, c + 1).getFormula()) sheet.getRange(at, c + 1).setValue('');
            });
          }
          const set = function (name, v) {
            const c = col(name);
            if (c === -1 || v === undefined || v === null || v === '') return;
            const cell = sheet.getRange(at, c + 1);
            if (cell.getFormula()) return;
            const o = opts(c);
            const val = LIST_COLUMNS.indexOf(name) !== -1 ? listValue_(o, v) : dropdownValue_(o, v);
            if (val !== null) cell.setValue(cellValue_(val, name));
          };
          if (b.build) set('archive build id', Number(b.build));
          set('version', b.version);
          set('platform', b.platform);
          if (b.link) set('source link', b.link);
          if (b.telegram) set('telegram', b.telegram);
          if (b.md5) set('md5', b.md5);
          if (b.recommended) set(RECOMMENDED_COLUMN, b.recommended);
          versionMeta_(b).forEach(function (m) { set(m[0], m[1]); });
        } catch (err) {
          // one version that can't be written doesn't stop the rest
          results.push({ id: id, error: 'version ' + (b.version || b.build || b.link || '?') + ' not written: ' + err });
        }
      });
    });
    if (addedRows.length) {
      SpreadsheetApp.flush();
      addedRows.forEach(function (a) {
        const got = cellText_(sheet.getRange(a.row, idCol + 1).getValue(), tz).trim();
        results.push(got === a.id ? { id: a.id, row: a.row, added: true }
          : { id: a.id, row: a.row, added: true, error: 'added in row ' + a.row + ', but the sheet gave it id ' + (got || '(none)') + ' instead of ' + a.id });
      });
    }
    // rows of builds taken off the site: from the bottom up, so the row numbers stay right
    // rows of builds taken off the site, and new build rows below their game: from the bottom up,
    // so the row numbers of the ones above stay right
    if (toDelete.length || newBuildRows.length) {
      SpreadsheetApp.flush();
      const ops = toDelete.filter(function (r, i) { return toDelete.indexOf(r) === i; }).map(function (r) { return { at: r, del: true }; })
        .concat(newBuildRows.map(function (p) { return { at: p.after + 0.5, ins: p }; }));
      ops.sort(function (a, b) { return b.at - a.at || (b.ins ? b.ins.seq : 0) - (a.ins ? a.ins.seq : 0); });
      ops.forEach(function (op) {
        if (op.del) { sheet.deleteRow(op.at); return; }
        insertBuildRow_(op.ins);
      });
      if (toDelete.length) results.push({ deletedRows: toDelete.length });
      if (newBuildRows.length) results.push({ newBuildRows: newBuildRows.length });
    }

    /** A new row for build p.b right below row p.after: a copy of the game's fullest row (formulas too), with the build's own cells */
    function insertBuildRow_(p) {
      const row = p.after + 1;
      sheet.insertRowAfter(p.after);
      const full = sheet.getRange(row, 1, 1, names.length);
      sheet.getRange(p.from + 1, 1, 1, names.length).copyTo(full); // the id formula, links, dropdowns
      full.clearNote();
      const f = formulas[p.from];
      const set = function (name, v) {
        const c = col(name);
        if (c === -1 || f[c] || v === undefined || v === null) return;
        const o = opts(c);
        const val = v === '' ? '' : LIST_COLUMNS.indexOf(name) !== -1 ? listValue_(o, v) : dropdownValue_(o, v);
        if (val !== null) sheet.getRange(row, c + 1).setValue(val === '' ? '' : cellValue_(val, name));
      };
      names.forEach(function (name, c) {
        if (f[c] || name === 'id' || !name) return;
        const keep = name === "name's" || FILL_COLUMNS.indexOf(name) !== -1 ||
          ['status', 'engine', 'source link', 'distributing platform', 'distributing', 'type'].indexOf(name) !== -1;
        if (!keep && !blank_(cellText_(values[p.from][c], tz))) sheet.getRange(row, c + 1).setValue('');
      });
      if (p.b.build) set('archive build id', Number(p.b.build));
      else set('archive build id', ''); // a link elsewhere: no build, the link in "source link"
      if (p.b.link) set('source link', p.b.link);
      set('version', p.b.version || '');
      set('platform', p.b.platform || '');
      if (p.b.telegram) set('telegram', p.b.telegram);
      if (p.b.md5) set('md5', p.b.md5);
      if (p.b.recommended) set(RECOMMENDED_COLUMN, p.b.recommended);
      versionMeta_(p.b).forEach(function (m) { set(m[0], m[1]); }); // else the game row's values (copied)
      set('added to the sheet', Utilities.formatDate(new Date(), tz, 'yyyy-MM-dd'));
    }
    // every game that was synced: empty cells get the value of its newest build
    const synced = (body.changes || []).map(function (c) { return String(c.id); }).concat((body.adds || []).map(function (a) { return String(a.id); }));
    if (synced.length) {
      SpreadsheetApp.flush();
      const fresh = sheet.getRange(1, 1, sheet.getLastRow(), names.length);
      fillEmptyCells_(sheet, names, fresh.getValues(), fresh.getFormulas(), idCol, synced, tz);
    }
    // builds the site put in the archive (they have an MD5): "last uploaded id's" on "backend" goes up to the
    // highest, so the formulas of "mare.by" and the download mirrors show their links
    let highest = 0;
    const scan = function (list) { (list || []).forEach(function (b) { if (b && b.md5 && /^\d+$/.test(String(b.build))) highest = Math.max(highest, Number(b.build)); }); };
    (body.changes || []).forEach(function (c) { scan(((c.set || {})._builds || {}).builds); if (c.add) scan(c.add.builds); });
    (body.adds || []).forEach(function (a) { scan(a.builds); });
    if (highest) {
      const up = raiseLastUploaded_(highest);
      if (up) results.push({ lastUploaded: up });
    }
    return { ok: true, results: results, nextId: nextId_() };
  } finally {
    lock.releaseLock();
  }
}

/* ---------- deleted and merged games: the whole row red / yellow ---------- */

/**
 * Two conditional format rules on "source": a row whose "additional information" starts with
 * "[Deleted from site" is red, "[Merged into #" yellow. As rules (not painted cells), so the row's
 * own colours come back by themselves when the marker goes (a game put back). Made once.
 */
function markColors_(sheet, infoCol, loud) {
  try {
    let n = infoCol + 1, letter = '';
    while (n > 0) { const m = (n - 1) % 26; letter = String.fromCharCode(65 + m) + letter; n = Math.floor((n - 1) / 26); }
    const cell = '$' + letter + FIRST_ROW;
    // "starts with" as two text comparisons, multiplied: no commas or semicolons in the formula, so it
    // works in every language setting of the sheet (a Dutch sheet wants ; where an English one wants ,)
    const deleted = '=(' + cell + '>="[Deleted from site")*(' + cell + '<"[Deleted from sitf")';
    const merged = '=(' + cell + '>="[Merged into #")*(' + cell + '<"[Merged into $")';
    const ours = function (f) { return /\[Deleted from sit|\[Merged into/.test(f); };
    const formulaOf = function (r) { const c = r.getBooleanCondition(); return c ? String((c.getCriteriaValues() || [])[0] || '') : ''; };
    const rules = sheet.getConditionalFormatRules();
    const others = rules.filter(function (r) { return !ours(formulaOf(r)); });
    if (rules.length - others.length === 2 && rules.some(function (r) { return formulaOf(r) === deleted; }) && rules.some(function (r) { return formulaOf(r) === merged; })) return;
    const range = sheet.getRange(FIRST_ROW, 1, Math.max(sheet.getMaxRows() - FIRST_ROW + 1, 1), sheet.getMaxColumns());
    const mine = [
      SpreadsheetApp.newConditionalFormatRule().whenFormulaSatisfied(deleted).setBackground('#f4c7c3').setRanges([range]).build(),
      SpreadsheetApp.newConditionalFormatRule().whenFormulaSatisfied(merged).setBackground('#fce8b2').setRanges([range]).build(),
    ];
    sheet.setConditionalFormatRules(mine.concat(others)); // first: they win over the other rules (older ones of ours are replaced)
  } catch (err) {
    console.warn('markColors_: ' + err);
    if (loud) throw err;
  }
}

/** Pick this at the top and click Run (once) to colour the deleted (red) and merged (yellow) rows that are marked already. */
function colourMarkedRows() {
  const sheet = sourceSheet_();
  if (!sheet) return;
  const infoCol = columnNames_(sheet).indexOf('additional information');
  if (infoCol === -1) { SpreadsheetApp.getActiveSpreadsheet().toast('No column "additional information" in "' + SOURCE_TAB + '".', 'Pony Games', 8); return; }
  markColors_(sheet, infoCol, true); // an error shows here
  // rows marked the old way (type "Deleted from site", no marker yet): the marker too
  const names = columnNames_(sheet);
  const typeCol = names.indexOf('type');
  const tz = SpreadsheetApp.getActiveSpreadsheet().getSpreadsheetTimeZone();
  let n = 0;
  if (typeCol !== -1 && sheet.getLastRow() >= FIRST_ROW) {
    const range = sheet.getRange(FIRST_ROW, 1, sheet.getLastRow() - FIRST_ROW + 1, names.length);
    const vals = range.getValues();
    const forms = range.getFormulas();
    vals.forEach(function (row, i) {
      if (!same_(row[typeCol], DELETED_TYPE) || forms[i][infoCol]) return;
      const cur = cellText_(row[infoCol], tz);
      if (/^\[(Deleted from site|Merged into #)/.test(cur)) return;
      sheet.getRange(FIRST_ROW + i, infoCol + 1).setValue('[Deleted from site] ' + cur);
      n++;
    });
  }
  SpreadsheetApp.getActiveSpreadsheet().toast('Deleted rows are red, merged rows yellow.' + (n ? ' Marked ' + n + ' rows that had the type "' + DELETED_TYPE + '".' : ''), 'Pony Games', 10);
}

/* ---------- deleted games: their old type (was a note on the name, now in the script's properties) ---------- */

function typesKey_(title) { return 'deltype:' + String(title || '').trim().toLowerCase(); }
function rememberType_(title, build, type) {
  const props = PropertiesService.getDocumentProperties();
  let t = {};
  try { t = JSON.parse(props.getProperty(typesKey_(title)) || '{}'); } catch (err) { t = {}; }
  t[build || '_'] = type;
  props.setProperty(typesKey_(title), JSON.stringify(t));
}
function rememberedType_(title, build) {
  let t = {};
  try { t = JSON.parse(PropertiesService.getDocumentProperties().getProperty(typesKey_(title)) || '{}'); } catch (err) { return ''; }
  return t[build || '_'] || t._ || Object.keys(t).map(function (k) { return t[k]; })[0] || '';
}
function forgetTypes_(title) { PropertiesService.getDocumentProperties().deleteProperty(typesKey_(title)); }

/**
 * Pick this at the top and click Run (once): removes every note this script made in the sheet
 * (they start with "Pony Games:", and the "Filled by pony.games" note of the copy tab). Notes
 * written by people stay. The old type of games deleted on the site is kept (in the script's
 * properties), so putting such a game back still works.
 */
function removeScriptNotes() {
  const ss = SpreadsheetApp.getActiveSpreadsheet();
  let removed = 0;
  ss.getSheets().forEach(function (sheet) {
    const lastRow = sheet.getLastRow(), lastCol = sheet.getLastColumn();
    if (lastRow < 1 || lastCol < 1) return;
    const range = sheet.getRange(1, 1, lastRow, lastCol);
    const notes = range.getNotes();
    let changed = false;
    let nameCol = -1, typeCol = -1, buildCol = -1;
    if (sheet.getName() === SOURCE_TAB) {
      const names = columnNames_(sheet);
      nameCol = names.indexOf("name's"); typeCol = names.indexOf('type'); buildCol = names.indexOf('archive build id');
    }
    const values = nameCol !== -1 ? range.getValues() : null;
    for (let r = 0; r < notes.length; r++) {
      for (let c = 0; c < notes[r].length; c++) {
        const n = String(notes[r][c] || '');
        if (n.indexOf(NOTE_PREFIX) !== 0 && n.indexOf('Filled by pony.games') !== 0) continue;
        // a deleted game's old type: keep it before the note goes
        const m = /type was "([^"]*)"/.exec(n);
        if (m && values && c === nameCol) rememberType_(values[r][nameCol], buildCol !== -1 ? String(values[r][buildCol]).trim() : '', m[1]);
        notes[r][c] = '';
        changed = true;
        removed++;
      }
    }
    if (changed) range.setNotes(notes);
  });
  ss.toast('Removed ' + removed + ' note(s) made by the Pony Games script. Other notes stay.', 'Pony Games', 10);
}

// opening the web app URL in a browser shows that it's running
function doGet() {
  return reply_({ ok: true, info: 'Pony Games sheet sync is running. The site sends updates with POST.' });
}

function reply_(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj)).setMimeType(ContentService.MimeType.JSON);
}
