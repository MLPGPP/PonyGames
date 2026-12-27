/* Admin editor: add/remove rows (tags, downloads), warn before leaving with unsaved changes. */
(function () {
  "use strict";
  document.addEventListener("click", function (e) {
    var add = e.target.closest("[data-add-row]");
    if (add) {
      var kind = add.dataset.addRow;
      var tpl = document.querySelector('template[data-template="' + kind + '"]');
      var box = document.querySelector('[data-rows="' + kind + '"]');
      if (tpl && box) {
        var row = tpl.content.firstElementChild.cloneNode(true);
        box.appendChild(row);
        var first = row.querySelector("input,select,textarea");
        if (first) first.focus();
        dirty = true;
      }
      return;
    }
    var mv = e.target.closest("[data-move-row]");
    if (mv) {
      // move a row up or down (the order is kept when saved)
      var r = mv.closest(".dlrow, .row") || mv.parentElement;
      var other = mv.dataset.moveRow === "-1" ? r.previousElementSibling : r.nextElementSibling;
      if (other && !other.matches(".dlrow, .row")) other = null; // not past a platform's heading
      if (other) { mv.dataset.moveRow === "-1" ? r.parentNode.insertBefore(r, other) : r.parentNode.insertBefore(other, r); dirty = true; }
      return;
    }
    var rm = e.target.closest("[data-remove-row]");
    if (rm) {
      rm.parentElement.remove();
      dirty = true;
    }
  });

  // one recommended version per platform: marking one takes it off the others of that platform
  document.addEventListener("change", function (e) {
    var sel = e.target;
    if (!sel.matches || !sel.matches('select[name="dl_rec[]"]') || sel.value !== "1") return;
    var row = sel.closest(".dlrow");
    var lab = function (r) { var i = r.querySelector('[name="dl_label[]"]'); return (i ? i.value : "").trim().toLowerCase(); };
    var plat = lab(row);
    document.querySelectorAll('[data-rows="dl"] .dlrow').forEach(function (r) {
      var s = r.querySelector('select[name="dl_rec[]"]');
      if (r !== row && s && s.value === "1" && lab(r) === plat) s.value = "";
    });
  });

  var dirty = false;
  var editor = document.querySelector("form.editor");
  if (editor) {
    editor.addEventListener("input", function () { dirty = true; });
    editor.addEventListener("submit", function () { dirty = false; });
    window.addEventListener("beforeunload", function (e) {
      if (dirty) { e.preventDefault(); e.returnValue = ""; }
    });
  }
})();

/* buttons that ask first */
document.addEventListener("click", function (e) {
  var b = e.target.closest("[data-confirm]");
  if (b && !window.confirm(b.dataset.confirm)) e.preventDefault();
});

/* Share links (links.php): copy a link, select it on click, confirm before deleting. */
(function () {
  "use strict";
  document.addEventListener("click", function (e) {
    var btn = e.target.closest("[data-copy]");
    if (btn) {
      var text = btn.getAttribute("data-copy");
      var done = function () { var t = btn.textContent; btn.textContent = "Copied!"; setTimeout(function () { btn.textContent = t; }, 1500); };
      if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done, function () {});
      else { var inp = btn.parentElement.querySelector("input"); if (inp) { inp.select(); document.execCommand("copy"); done(); } }
      return;
    }
    var sel = e.target.closest("[data-select-all]");
    if (sel) sel.select();
  });
  document.addEventListener("submit", function (e) {
    var f = e.target.closest("form[data-confirm]");
    if (f && !window.confirm(f.getAttribute("data-confirm"))) e.preventDefault();
  });
})();


// games list: "All on this page" ticks every game's box
document.addEventListener("change", (e) => {
  const all = e.target.closest ? e.target.closest("[data-check-all]") : null;
  if (!all) return;
  document.querySelectorAll('input[name="ids[]"][form="bulk"]').forEach((box) => { box.checked = all.checked; });
  // (Google Sheet page: the boxes are inside its own form)
  const name = all.getAttribute("data-check-all") || "ids[]"; // Archive → Not on the site: "builds[]"
  if (all.form) all.form.querySelectorAll(`input[name="${name}"]`).forEach((box) => { box.checked = all.checked; });
});

// a slow form (like getting the games from the sheet): say it's busy
document.addEventListener("submit", (e) => {
  const form = e.target;
  if (!form.dataset || !form.dataset.busy) return;
  const btn = form.querySelector("button");
  if (btn) setTimeout(() => { btn.disabled = true; btn.textContent = form.dataset.busy; });
});

/**
 * The answer of admin/builds.php. When it isn't the site's JSON, something in between answered
 * (Cloudflare, nginx or the aaPanel firewall): say who, and what its page says, so it can be found.
 */
async function readAnswer(res) {
  const text = await res.text();
  try {
    return JSON.parse(text);
  } catch {
    const title = (text.match(/<title[^>]*>([^<]*)<\/title>/i) || [])[1] || text.replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").trim().slice(0, 80);
    // through Cloudflare every answer has its header; nginx's own error pages say "nginx" at the bottom
    const nginx = /<center>\s*nginx/i.test(text) ? "nginx" : "";
    const viaCf = res.headers.get("cf-ray") ? " via Cloudflare" : "";
    const who = (nginx || (viaCf ? "Cloudflare" : res.headers.get("server") || "the web server")) + (nginx ? viaCf : "");
    console.warn(`builds.php: HTTP ${res.status} from ${who}, not from the site:`, text.slice(0, 2000));
    return { error: `HTTP ${res.status} from ${who}${title ? ` (“${title.trim()}”)` : ""}, the request didn't reach the site` };
  }
}

// games and mods: upload a build to the archive's file server, piece by piece (admin/builds.php)
(() => {
  const rows = document.querySelector("[data-builds-game]");
  if (!rows) return;
  const game = rows.dataset.buildsGame;
  const csrf = rows.dataset.csrf;
  const collection = rows.dataset.buildsCollection || "games"; // "mods": the mods folder, with its own numbers
  const call = async (action, body, headers = {}) => {
    if (!(body instanceof Blob)) body = { ...(body || {}), collection };
    const res = await fetch(`builds.php?action=${action}`, {
      method: "POST",
      headers: { "X-CSRF": csrf, ...(body instanceof Blob ? {} : { "Content-Type": "application/json" }), ...headers },
      body: body instanceof Blob ? body : JSON.stringify(body || {}),
    });
    const data = await readAnswer(res);
    if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
    return data;
  };
  const mb = (n) => `${(n / 1048576).toFixed(n < 10485760 ? 1 : 0)} MB`;
  let busy = 0;
  window.addEventListener("beforeunload", (e) => { if (busy) { e.preventDefault(); e.returnValue = ""; } });

  // MD5 in pieces (for checking uploads): new Md5(); .update(Uint8Array) as often as needed; .hex()
  class Md5 {
    constructor() {
      this.s = new Int32Array([0x67452301, -271733879, -1732584194, 271733878]);
      this.buf = new Uint8Array(64); this.n = 0; this.len = 0;
      this.w = new Int32Array(16);
    }
    static K = (() => { const k = new Int32Array(64); for (let i = 0; i < 64; i++) k[i] = Math.floor(Math.abs(Math.sin(i + 1)) * 4294967296) | 0; return k; })();
    static R = [7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22, 5, 9, 14, 20, 5, 9, 14, 20, 5, 9, 14, 20, 5, 9, 14, 20,
      4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23, 6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21];
    block(b, o) {
      const w = this.w, K = Md5.K, R = Md5.R;
      for (let i = 0; i < 16; i++) w[i] = b[o + i * 4] | (b[o + i * 4 + 1] << 8) | (b[o + i * 4 + 2] << 16) | (b[o + i * 4 + 3] << 24);
      let a = this.s[0], bb = this.s[1], c = this.s[2], d = this.s[3];
      for (let i = 0; i < 64; i++) {
        let f, g;
        if (i < 16) { f = (bb & c) | (~bb & d); g = i; }
        else if (i < 32) { f = (d & bb) | (~d & c); g = (5 * i + 1) & 15; }
        else if (i < 48) { f = bb ^ c ^ d; g = (3 * i + 5) & 15; }
        else { f = c ^ (bb | ~d); g = (7 * i) & 15; }
        const t = d; d = c; c = bb;
        const x = (a + f + K[i] + w[g]) | 0;
        bb = (bb + ((x << R[i]) | (x >>> (32 - R[i])))) | 0;
        a = t;
      }
      this.s[0] = (this.s[0] + a) | 0; this.s[1] = (this.s[1] + bb) | 0; this.s[2] = (this.s[2] + c) | 0; this.s[3] = (this.s[3] + d) | 0;
    }
    update(data) {
      let i = 0;
      this.len += data.length;
      if (this.n) {
        while (this.n < 64 && i < data.length) this.buf[this.n++] = data[i++];
        if (this.n < 64) return;
        this.block(this.buf, 0); this.n = 0;
      }
      for (; i + 64 <= data.length; i += 64) this.block(data, i);
      while (i < data.length) this.buf[this.n++] = data[i++];
    }
    hex() {
      const bits = this.len * 8;
      const pad = new Uint8Array(((this.n < 56 ? 56 : 120) - this.n) + 8);
      pad[0] = 0x80;
      const lo = bits % 4294967296, hi = Math.floor(bits / 4294967296);
      for (let i = 0; i < 4; i++) { pad[pad.length - 8 + i] = (lo >>> (8 * i)) & 255; pad[pad.length - 4 + i] = (hi >>> (8 * i)) & 255; }
      this.update(pad);
      let out = "";
      for (const v of this.s) for (let i = 0; i < 4; i++) out += ((v >>> (8 * i)) & 255).toString(16).padStart(2, "0");
      return out.toUpperCase();
    }
  }

  const upload = async (row, file) => {
    const status = row.querySelector(".dlrow__status");
    const btn = row.querySelector("[data-build-upload]");
    const set = (t) => { status.textContent = t; };
    let token = null;
    let cancelled = false;
    const cancel = document.createElement("button");
    cancel.type = "button"; cancel.className = "small"; cancel.textContent = "Cancel";
    cancel.addEventListener("click", () => { cancelled = true; });
    btn.hidden = true; btn.after(cancel);
    busy++;
    try {
      // a row with a build id: a new file for that build (same id); else a new build
      const existing = (row.querySelector('[name="dl_build[]"]').value || "").trim();
      set(existing ? `Replacing the file of build ${existing}…` : "Getting a build id…");
      const start = await call("start", { game, name: file.name, size: file.size, build: existing });
      token = start.token;
      set(`Build ${start.build}: uploading ${mb(file.size)}…`);
      let offset = 0;
      const md5 = new Md5(); // of the file on this computer, to check what arrived
      // Every piece has to be done within Cloudflare's 100 seconds, and the server passes it on to the
      // file server only as fast as its connection allows. So start small, measure, and make the
      // pieces as big as fits in about 25 seconds (at most what the server takes, start.chunk).
      let size = Math.min(start.chunk, 1024 * 1024); // pieces of 1 MB: the line to the file server is ~7× faster for small pieces than for one big one (Archive → Check speed test)
      let speed = 0; // bytes per second, as measured
      while (offset < file.size) {
        if (cancelled) throw new Error("cancelled");
        const piece = file.slice(offset, offset + size);
        const tPiece = performance.now();
        md5.update(new Uint8Array(await piece.arrayBuffer()));
        let done = null;
        for (let attempt = 1; !done; attempt++) {
          try {
            done = await call("chunk", piece, { "X-Upload-Token": token, "X-Upload-Offset": String(offset), "Content-Type": "application/octet-stream" });
          } catch (err) {
            // Cloudflare stops waiting after 100 s, but the server goes on sending the piece to the
            // file server: don't send it again, wait until the server says it arrived
            if (/didn't reach the site/.test(err.message)) {
              const end = offset + piece.size;
              const waitFrom = performance.now();
              while (!done) {
                if (cancelled) throw new Error("cancelled");
                await new Promise((r) => setTimeout(r, 5000));
                let st = null;
                try { st = await call("status", { token }); } catch { /* ask again */ }
                if (st?.failed) throw new Error(st.failed);
                if (st && st.done >= end) { done = { offset: end }; break; }
                if (performance.now() - waitFrom > 30 * 60 * 1000) throw err;
                set(`Build ${start.build}: the file server is still receiving ${mb(offset)}–${mb(end)} of ${mb(file.size)} (slow line, ${Math.round((performance.now() - waitFrom) / 1000) + 100} s so far)…`);
              }
              break;
            }
            if (attempt >= 4) throw err; // a short hiccup: try that piece again
            set(`Retrying… (${err.message})`);
            await new Promise((r) => setTimeout(r, 2000 * attempt));
          }
        }
        offset += piece.size;
        const secs = Math.max(0.2, (performance.now() - tPiece) / 1000);
        speed = speed ? speed * 0.5 + (piece.size / secs) * 0.5 : piece.size / secs;
        const left = speed > 0 ? Math.round((file.size - offset) / speed) : 0;
        const eta = left > 90 ? ` · about ${Math.round(left / 60)} min left` : left > 5 ? ` · about ${left} s left` : "";
        set(`Build ${start.build}: ${mb(offset)} of ${mb(file.size)} (${Math.floor((offset / file.size) * 100)}%) · ${Math.round(speed / 1024)} KB/s${eta}`);
      }
      const mine = md5.hex();
      set(`Build ${start.build}: checking that the file arrived whole (MD5)…`);
      let fin = null;
      try {
        fin = await call("finish", { token, md5: mine, size: file.size });
      } catch (err) {
        if (!/didn't reach the site/.test(err.message)) throw err;
        // working out the MD5 of a big file can take longer than nginx/Cloudflare wait: the server goes on, ask it for the answer
        const waitFrom = performance.now();
        while (!fin) {
          if (cancelled) throw new Error("cancelled");
          if (performance.now() - waitFrom > 30 * 60 * 1000) throw err;
          await new Promise((r) => setTimeout(r, 5000));
          set(`Build ${start.build}: the file server is still checking the MD5 of ${mb(file.size)} (${Math.round((performance.now() - waitFrom) / 1000) + 60} s so far)…`);
          let st = null;
          try { st = await call("status", { token }); } catch { /* ask again */ }
          if (st?.finished) {
            if (st.finished.code >= 400) { token = null; throw new Error(st.finished.data.error || "The check failed."); } // nothing to take back: the server already did
            fin = st.finished.data;
          }
        }
      }
      token = null;
      row.querySelector('[name="dl_build[]"]').value = fin.build;
      row.querySelector('[name="dl_url[]"]').value = collection === "mods" ? fin.url : ""; // a game's link is made from its build id
      row.querySelector('[name="dl_md5[]"]').value = fin.md5;
      const via = row.querySelector('[name="dl_distributor[]"]'); // a mod: it's now handed out by the archive
      if (via) via.value = "Archive";
      if (!fin.replaced) row.querySelector("[data-build-remove]")?.remove(); // that was the row's old build
      let flashText = fin.flashNote ? ` ⚠ ${fin.flashNote}` : "";
      if (fin.flash) {
        // a Flash game: it's also on flash.mare.by; add a "Play" row for it (when there isn't one)
        const labelEl = row.querySelector('[name="dl_label[]"]');
        if (!labelEl.value.trim()) labelEl.value = "Flash";
        const has = [...document.querySelectorAll('[data-rows="dl"] [name="dl_url[]"]')].some((i) => i.value.trim() === fin.flash);
        if (!has) {
          document.querySelector('[data-add-row="dl"]').click();
          const rows = document.querySelectorAll('[data-rows="dl"] .dlrow');
          const play = rows[rows.length - 1];
          play.querySelector('[name="dl_label[]"]').value = labelEl.value;
          play.querySelector('[name="dl_version[]"]').value = row.querySelector('[name="dl_version[]"]').value;
          play.querySelector('[name="dl_build[]"]').value = fin.build;
          play.querySelector('[name="dl_url[]"]').value = fin.flash;
          play.querySelector('[name="dl_button[]"]').value = "Play";
          play.querySelector('[name="dl_type[]"]').value = "web";
          play.querySelector('[name="dl_md5[]"]').value = fin.md5;
          row.after(play);
        }
        flashText = ` Also copied to the Flash folder as ${fin.build}/game.swf (${fin.flash})${has ? "" : ", with a Play row added below"}.`;
      }
      set((fin.replaced
        ? `✓ Build ${fin.build} now has ${fin.file} (the old file is deleted), MD5 ${fin.md5} checked: it arrived whole. Save the game.`
        : `✓ Uploaded as build ${fin.build} (${fin.file}), MD5 ${fin.md5} checked: it arrived whole. Save the ${collection === "mods" ? "mod" : "game"} to put it on the site.`) + flashText);
      status.classList.remove("muted");
    } catch (err) {
      if (token) { try { await call("abort", { token }); } catch { /* the folder stays; harmless */ } }
      set(err.message === "cancelled" ? "Upload cancelled." : `✗ ${err.message}`);
    } finally {
      busy--;
      cancel.remove(); btn.hidden = false;
    }
  };

  document.addEventListener("click", async (e) => {
    const up = e.target.closest("[data-build-upload]");
    if (up) {
      const row = up.closest(".dlrow");
      const pick = document.createElement("input");
      pick.type = "file";
      pick.addEventListener("change", () => {
        if (!pick.files[0]) return;
        const existing = (row.querySelector('[name="dl_build[]"]').value || "").trim();
        if (existing && !window.confirm(`Replace the file of build ${existing}?\n\nThe build keeps its id and folder; its old file is deleted once the new one is complete.\n\n(For a new build with its own id, add a row with ＋ instead.)`)) return;
        upload(row, pick.files[0]);
      });
      pick.click();
      return;
    }
    const purge = e.target.closest("[data-build-purge]");
    if (purge) {
      if (!window.confirm(`Delete build ${purge.dataset.build} for good?\n\nIts folder is deleted from the file server and can't be restored. Its number is never given out again.`)) return;
      purge.disabled = true;
      try {
        await call("purge", { trash: purge.dataset.buildPurge, game, build: purge.dataset.build });
        window.location.reload();
      } catch (err) {
        purge.disabled = false;
        window.alert(err.message);
      }
      return;
    }
    const rm = e.target.closest("[data-build-remove], [data-build-restore]");
    if (!rm) return;
    const removing = rm.hasAttribute("data-build-remove");
    const build = removing ? rm.dataset.buildRemove : rm.dataset.buildRestore;
    if (removing && !window.confirm(`Remove build ${build}?\n\nIts folder goes to the trash on the file server and its download(s) leave the site. You can restore it later.`)) return;
    rm.disabled = true;
    try {
      await call(removing ? "remove" : "restore", { game, build });
      window.location.reload();
    } catch (err) {
      rm.disabled = false;
      window.alert(err.message);
    }
  });
})();

// archive page: the trash buttons, and filling in missing MD5s (admin/builds.php)
(() => {
  const page = document.querySelector("[data-archive]");
  if (!page) return;
  const csrf = page.dataset.csrf;
  const call = async (action, body) => {
    const res = await fetch(`builds.php?action=${action}`, { method: "POST", headers: { "X-CSRF": csrf, "Content-Type": "application/json" }, body: JSON.stringify(body || {}) });
    const data = await readAnswer(res);
    if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
    return data;
  };
  page.addEventListener("click", (e) => {
    // click an MD5 to copy all of it
    const md5 = e.target.closest("[data-copy]");
    if (!md5) return;
    navigator.clipboard?.writeText(md5.dataset.copy).then(() => {
      md5.classList.add("copied");
      setTimeout(() => md5.classList.remove("copied"), 1200);
    });
  });
  page.addEventListener("click", async (e) => {
    const btn = e.target.closest("[data-archive-do]");
    if (!btn) return;
    const what = btn.dataset.archiveDo;
    const name = btn.dataset.trash || btn.dataset.build;
    const ask = {
      purge: `Delete ${name} for good?\n\nThe folder is deleted from the file server and can't be restored. If the build never had a download (a test), its build id can be used again; otherwise it is never given out again.`,
      restore: `Restore build ${btn.dataset.build}? Its download comes back on the ${btn.dataset.collection === "mods" ? "mod" : "game"}.`,
      "restore-folder": `Put ${name} back in the builds folder? (No game on the site has it; add a download for it yourself.)`,
      forget: btn.dataset.collection === "mods" ? `Forget mod build ${btn.dataset.build}?\n\nIts number can then be given to a new mod upload: a link to it out there would then lead to the new file.${Number(btn.dataset.count) ? `\n\nIt has ${btn.dataset.count} downloads.` : ""}` : `Forget build ${btn.dataset.build}?\n\nIts id can then be given to a new upload, and its row in the sheet is deleted.${Number(btn.dataset.count) ? `\n\nIt has ${btn.dataset.count} downloads: links to it out there would then lead to the new build.` : ""}`,
    }[what];
    if (ask && !window.confirm(ask)) return;
    btn.disabled = true;
    try {
      await call(what, { trash: btn.dataset.trash, game: btn.dataset.game, build: btn.dataset.build, collection: btn.dataset.collection || "games" });
      window.location.reload();
    } catch (err) {
      btn.disabled = false;
      window.alert(err.message);
    }
  });
  const flashRun = page.querySelector("[data-flash-run]");
  if (flashRun) {
    flashRun.addEventListener("click", async () => {
      flashRun.disabled = true;
      const status = page.querySelector("[data-flash-status]");
      const ids = flashRun.dataset.ids.split(",").filter(Boolean);
      const errors = [];
      let done = 0;
      for (const build of ids) {
        try { await call("flash-copy", { build }); done++; } catch (err) { errors.push(`${build}: ${err.message}`); }
        status.textContent = `${done} of ${ids.length} copied${errors.length ? `, ${errors.length} failed` : ""}…`;
      }
      status.textContent = `✓ ${done} copied to Flash${errors.length ? `; failed: ${errors.join("; ")}` : ""}. Reload to see them.`;
    });
  }
  const run = page.querySelector("[data-md5-run]");
  if (!run) return;
  const status = page.querySelector("[data-md5-status]");
  let stop = false;
  run.addEventListener("click", async () => {
    if (run.dataset.running) { stop = true; run.textContent = "Stopping…"; return; }
    run.dataset.running = "1"; stop = false;
    run.textContent = "Stop";
    const skip = [];
    let read = 0, made = 0, filled = 0, hiccups = 0;
    const errors = [];
    const wait = (ms) => new Promise((r) => setTimeout(r, ms));
    try {
      for (;;) {
        let r;
        try {
          r = await call("md5-next", { skip });
          hiccups = 0;
        } catch (err) {
          // a call that timed out (Cloudflare) or got no answer: wait a moment and go on
          if (++hiccups > 5) throw err;
          status.textContent = `The server didn't answer (${err.message}); trying again…`;
          await wait(5000);
          continue;
        }
        r.done.forEach((d) => (d.how === "made" ? made++ : read++));
        filled += r.filled;
        r.failed.forEach((f) => { skip.push(f.id); errors.push(`${f.id}: ${f.error}`); });
        const fail = errors.length ? ` · ${errors.length} failed` : "";
        const now = (r.working || []).map((w) => `build ${w.id} (${w.file}, ${w.size}, ${Math.round(w.secs / 60)} min)`).join(", ");
        status.textContent = r.leftRead
          ? `Reading the hash files: ${read} read, ${r.leftRead} to go${fail}…`
          : r.leftMake
            ? `${read} hash files read. Making the missing ones on the file server (big builds can take many minutes; you can leave this page open or come back later): ${made} made, ${r.leftMake} to go${now ? ` · busy: ${now}` : ""}${fail}…`
            : "";
        if (stop) break;
        if (!r.left && !(r.working || []).length) break;
        // only slow ones left, busy on the server: ask again in a while
        if (!r.done.length && !r.failed.length && !r.started) await wait((r.working || []).length ? 10000 : 3000);
        if (!r.done.length && !r.failed.length && !r.started && !(r.working || []).length) break;
      }
      status.textContent = `${stop ? "Stopped" : "✓ Done"}: ${read} hash file${read === 1 ? "" : "s"} read, ${made} made, ${filled} MD5${filled === 1 ? "" : "s"} filled in on the site${errors.length ? `; failed: ${errors.join("; ")}` : ""}. Reload to see them${stop ? "; press again to go on (builds still busy on the server carry on)" : ""}.`;
    } catch (err) {
      status.textContent = `✗ ${err.message} (${read} read, ${made} made so far; press again to go on)`;
    }
    delete run.dataset.running;
    run.textContent = "Check the hash files";
  });
})();

// archive → check: the upload tests (admin/builds.php probe / selftest)
(() => {
  const page = document.querySelector("[data-archive]");
  if (!page) return;
  const csrf = page.dataset.csrf;
  const probe = page.querySelector("[data-check-probe]");
  if (probe) probe.addEventListener("click", async () => {
    const out = page.querySelector("[data-check-probe-result]");
    const size = Number(probe.dataset.checkProbe);
    probe.disabled = true;
    out.textContent = "Sending…";
    const t = performance.now();
    try {
      const res = await fetch("builds.php?action=probe", { method: "POST", headers: { "X-CSRF": csrf, "X-Probe-Size": String(size), "Content-Type": "application/octet-stream" }, body: new Blob([new Uint8Array(size)]) });
      const secs = ((performance.now() - t) / 1000).toFixed(1);
      if (res.status === 413) { out.textContent = `✗ HTTP 413 (too big): raise nginx's client_max_body_size in aaPanel to 40M or more (or Cloudflare blocked it).`; return; }
      const data = await res.json().catch(() => ({}));
      if (!res.ok) { out.textContent = `✗ HTTP ${res.status} ${data.error || ""}`; return; }
      out.textContent = data.bytes === size
        ? `✓ ${(size / 1048576).toFixed(1)} MB arrived complete in ${secs} s (≈ ${(size / 1048576 / secs).toFixed(1)} MB/s from your browser).`
        : `✗ Only ${data.bytes} of ${size} bytes arrived: PHP's post_max_size is probably smaller than a piece.`;
    } catch (err) {
      out.textContent = `✗ ${err.message}`;
    } finally {
      probe.disabled = false;
    }
  });
  const self = page.querySelector("[data-check-selftest]");
  if (self) self.addEventListener("click", async () => {
    const out = page.querySelector("[data-check-selftest-result]");
    const list = page.querySelector("[data-check-steps]");
    self.disabled = true;
    out.textContent = "Testing…";
    try {
      const res = await fetch("builds.php?action=selftest", { method: "POST", headers: { "X-CSRF": csrf, "Content-Type": "application/json" }, body: "{}" });
      const data = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
      if (data.error) throw new Error(data.error);
      list.innerHTML = "";
      data.steps.forEach((s) => {
        const li = document.createElement("li");
        li.className = s.ok ? "is-ok" : "is-bad";
        li.textContent = `${s.ok ? "✓" : "✗"} ${s.name} (${s.ms} ms)${s.detail ? ` — ${s.detail}` : ""}`;
        list.appendChild(li);
      });
      list.hidden = false;
      out.textContent = data.ok ? "✓ Uploading to the file server works." : "✗ Something went wrong, see the steps.";
    } catch (err) {
      out.textContent = `✗ ${err.message}`;
    } finally {
      self.disabled = false;
    }
  });
})();

/* Mods (admin/mods.php): the platform ticks of a download row go into its hidden dl_os[] (one value per row, like the other fields) */
document.addEventListener("change", function (e) {
  var box = e.target.closest && e.target.closest(".dlrow__os");
  if (!box || !e.target.hasAttribute("data-os")) return;
  var picked = Array.prototype.filter.call(box.querySelectorAll("[data-os]"), function (c) { return c.checked; }).map(function (c) { return c.value; });
  box.querySelector('input[type="hidden"]').value = picked.join(",");
});

// a <select data-other-select> with "Something else…" (value "other") shows the field after it (data-other-field)
(() => {
  document.querySelectorAll("select[data-other-select]").forEach((sel) => {
    const field = sel.closest("label")?.nextElementSibling;
    if (!field || !field.hasAttribute("data-other-field")) return;
    const sync = () => {
      field.hidden = sel.value !== "other";
      if (!field.hidden) field.querySelector("input")?.focus();
    };
    sel.addEventListener("change", sync);
    field.hidden = sel.value !== "other";
  });
})();

/* The game and mod editors: each archive build's file name and size beside its row (api/build-names.php) */
(function () {
  "use strict";
  var box = document.querySelector('[data-rows="dl"]');
  if (!box) return;
  var kind = /mods\.php/.test(location.pathname) ? "mods" : "builds";
  var mb = function (n) { return n >= 1073741824 ? (n / 1073741824).toFixed(1) + " GB" : (n / 1048576).toFixed(n < 10485760 ? 1 : 0) + " MB"; };
  var rows = Array.prototype.filter.call(box.querySelectorAll(".dlrow"), function (r) {
    var b = r.querySelector('[name="dl_build[]"]');
    return b && /^\d+$/.test(b.value.trim());
  });
  if (!rows.length) return;
  var ids = rows.map(function (r) { return r.querySelector('[name="dl_build[]"]').value.trim(); });
  fetch("/api/build-names.php?" + kind + "=" + Array.from(new Set(ids)).join(","))
    .then(function (res) { return res.ok ? res.json() : { files: {} }; })
    .then(function (d) {
      var files = d.files || {};
      rows.forEach(function (r, i) {
        var f = files[ids[i]];
        if (!f) return;
        var span = document.createElement("span");
        span.className = "dlrow__file";
        span.title = f.name + " (build " + ids[i] + " in the archive)";
        // a long name is cut short, the size always shows
        var nm = document.createElement("span");
        nm.className = "dlrow__file-name";
        nm.textContent = "📄 " + f.name;
        span.appendChild(nm);
        if (f.size) { var sz = document.createElement("span"); sz.className = "dlrow__file-size"; sz.textContent = mb(f.size); span.appendChild(sz); }
        var status = r.querySelector(".dlrow__status");
        (status ? status.parentNode : r).insertBefore(span, status || null);
      });
    })
    .catch(function () { /* no names: the rows stay as they are */ });
})();

// Forms with many download rows (data-pack): the list fields (dl_url[] …) go in one field "_packed",
// because PHP drops every field after max_input_vars (usually 1000) without a word. See post_unpack().
document.querySelectorAll("form[data-pack]").forEach((form) => {
  const restore = () => {
    form.querySelectorAll("[data-packed-name]").forEach((el) => { el.name = el.dataset.packedName; delete el.dataset.packedName; });
    form.querySelectorAll("input[name=_packed]").forEach((el) => el.remove());
  };
  form.addEventListener("submit", (e) => {
    if (e.defaultPrevented) return;
    restore();
    const packed = {};
    for (const [k, v] of new FormData(form, e.submitter || undefined).entries()) {
      if (k.endsWith("]") && typeof v === "string") (packed[k] = packed[k] || []).push(v);
    }
    form.querySelectorAll("[name]").forEach((el) => {
      if (el.name.endsWith("]") && el.type !== "file" && el !== e.submitter) { el.dataset.packedName = el.name; el.removeAttribute("name"); }
    });
    if (e.submitter && e.submitter.name && e.submitter.name.endsWith("]")) delete packed[e.submitter.name];
    const input = document.createElement("input");
    input.type = "hidden"; input.name = "_packed"; input.value = JSON.stringify(packed);
    form.appendChild(input);
  });
  window.addEventListener("pageshow", restore); // back to the page: the fields keep their names
});
