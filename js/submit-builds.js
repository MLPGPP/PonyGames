/* Game files with a submission (submit.php, api/submit-build.php): each file goes up in pieces,
   straight on to the archive's file server, into a waiting folder. The archive number (build id)
   is only made when a moderator accepts the submission. */
"use strict";
(() => {
  const rowsEl = document.getElementById("build-rows");
  const input = document.getElementById("build-input");
  const tpl = document.getElementById("build-row");
  if (!rowsEl) return;
  // games: a file can also be uploaded in a row of "Downloads & links" (its ⬆ Upload), in place of a link
  const linkRowsEl = document.getElementById("link-rows");
  const max = Number(rowsEl.dataset.max || 5);
  const maxBytes = Number(rowsEl.dataset.maxBytes || 0);
  let busy = 0;
  // the form waits while files are still going up (js/submit.js asks this)
  window.pgBuildsBusy = () => busy > 0;
  window.addEventListener("beforeunload", (e) => { if (busy) { e.preventDefault(); e.returnValue = ""; } });

  const call = async (action, body, headers = {}) => {
    const isBlob = body instanceof Blob;
    const res = await fetch(`/api/submit-build.php?action=${action}`, {
      method: "POST",
      credentials: "same-origin",
      headers: { "X-Requested-With": "pony-games", ...(isBlob ? {} : { "Content-Type": "application/json" }), ...headers },
      body: isBlob ? body : JSON.stringify(body || {}),
    });
    let data = {};
    try { data = await res.json(); } catch { data = { error: res.status >= 500 || res.status === 0 ? "The request didn't reach the site (HTTP " + res.status + ")" : "HTTP " + res.status }; }
    if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
    return data;
  };
  const mb = (n) => (n >= 1073741824 ? `${(n / 1073741824).toFixed(1)} GB` : `${(n / 1048576).toFixed(n < 10485760 ? 1 : 0)} MB`);

  // MD5 in pieces, to check that the file arrived whole (the same as in admin/admin.js)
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

  const rowsCount = () => rowsEl.querySelectorAll(".build-row").length + document.querySelectorAll(".link-row--file").length;
  async function upload(row, file, tokenSel = "[name='build_token[]']") {
    const status = row.querySelector("[data-status]");
    const set = (t) => { status.textContent = t; };
    let token = null;
    row.cancelled = false;
    busy++;
    row.classList.add("is-busy");
    try {
      set("Starting…");
      const start = await call("start", { name: file.name, size: file.size });
      token = start.token;
      row.dataset.token = token;
      let offset = 0;
      const md5 = new Md5();
      const size = Math.min(start.chunk || 1048576, 1048576);
      let speed = 0;
      while (offset < file.size) {
        if (row.cancelled) throw new Error("cancelled");
        const piece = file.slice(offset, offset + size);
        const t0 = performance.now();
        md5.update(new Uint8Array(await piece.arrayBuffer()));
        let done = null;
        for (let attempt = 1; !done; attempt++) {
          try {
            done = await call("chunk", piece, { "X-Upload-Token": token, "X-Upload-Offset": String(offset), "Content-Type": "application/octet-stream" });
          } catch (err) {
            if (/didn't reach the site/.test(err.message)) {
              // the server goes on sending the piece: wait until it says it arrived
              const end = offset + piece.size;
              for (let w = 0; w < 360 && !done; w++) {
                if (row.cancelled) throw new Error("cancelled");
                await new Promise((r) => setTimeout(r, 5000));
                try { const st = await call("status", { token }); if (st.done >= end) done = { offset: end }; } catch { /* ask again */ }
              }
              if (!done) throw err;
              break;
            }
            if (attempt >= 4) throw err;
            set(`Retrying… (${err.message})`);
            await new Promise((r) => setTimeout(r, 2000 * attempt));
          }
        }
        offset += piece.size;
        const secs = Math.max(0.2, (performance.now() - t0) / 1000);
        speed = speed ? speed * 0.5 + (piece.size / secs) * 0.5 : piece.size / secs;
        const left = speed > 0 ? Math.round((file.size - offset) / speed) : 0;
        set(`Uploading: ${mb(offset)} of ${mb(file.size)} (${Math.floor((offset / file.size) * 100)}%)${left > 90 ? ` · about ${Math.round(left / 60)} min left` : left > 5 ? ` · about ${left} s left` : ""}`);
      }
      set("Checking that the file arrived whole…");
      let fin = null;
      try {
        fin = await call("finish", { token, md5: md5.hex() });
      } catch (err) {
        if (!/didn't reach the site/.test(err.message)) throw err;
        // checking a big file can take longer than the line waits: the server goes on, ask it for the answer
        for (let w = 0; w < 360 && !fin; w++) {
          if (row.cancelled) throw new Error("cancelled");
          await new Promise((r) => setTimeout(r, 5000));
          set("Still checking that the file arrived whole…");
          let st = null;
          try { st = await call("status", { token }); } catch { /* ask again */ }
          if (st && st.finished) {
            if (st.finished.code >= 400) throw new Error(st.finished.data.error || "The check failed.");
            fin = st.finished.data;
          }
        }
        if (!fin) throw err;
      }
      row.querySelector(tokenSel).value = fin.token;
      set(`✓ Uploaded (${mb(fin.size)}). It gets its archive number when a moderator accepts the submission.`);
      row.classList.add("is-done");
    } catch (err) {
      if (token) { try { await call("abort", { token }); } catch { /* gone */ } }
      if (err.message === "cancelled") { row.remove(); return; }
      set(`✗ ${err.message}`);
      row.classList.add("is-error");
      row.querySelector(tokenSel).value = "";
      if (row.classList.contains("link-row--file")) unfileRow(row); // a row of "Downloads & links": a link can go in again
    } finally {
      busy--;
      row.classList.remove("is-busy");
    }
  }

  // a file in a row of "Downloads & links"
  function unfileRow(row) {
    row.classList.remove("link-row--file", "is-done");
    row.querySelector(".link-row__url label").hidden = false;
    const up = row.querySelector(".link-row__upload");
    if (up) up.hidden = false;
    row.querySelector("[data-filename]").hidden = true;
  }
  if (linkRowsEl) {
    // one per row: a link typed in → no ⬆ File in that row (until the link is emptied again)
    const syncUpload = (row) => {
      const up = row.querySelector(".link-row__upload");
      if (!up || row.classList.contains("link-row--file")) return;
      const hasUrl = row.querySelector("[name='link_url[]']").value.trim() !== "";
      up.classList.toggle("is-off", hasUrl);
      up.title = hasUrl ? "This row has a link. Empty it, or add a new row, to upload a file instead" : "Upload the file itself instead of a link";
      up.querySelector("input").disabled = hasUrl;
    };
    linkRowsEl.addEventListener("input", (e) => { if (e.target.name === "link_url[]") syncUpload(e.target.closest(".link-row")); });
    new MutationObserver(() => linkRowsEl.querySelectorAll(".link-row").forEach(syncUpload)).observe(linkRowsEl, { childList: true, subtree: true });
    linkRowsEl.addEventListener("change", (e) => {
      const inp = e.target.closest("[data-row-upload]");
      if (!inp) return;
      const file = inp.files && inp.files[0];
      inp.value = "";
      if (!file) return;
      const row = inp.closest(".link-row");
      if (row.querySelector("[name='link_url[]']").value.trim()) return; // a row has a link or a file, not both
      const status = row.querySelector("[data-status]");
      status.hidden = false;
      row.classList.remove("is-error");
      if (rowsCount() >= max) { status.textContent = `At most ${max} files per submission.`; return; }
      if (maxBytes && file.size > maxBytes) { status.textContent = `“${file.name}” is too big (at most ${mb(maxBytes)}). Share a download link instead.`; return; }
      row.classList.add("link-row--file");
      row.querySelector("[name='link_url[]']").value = "";
      row.querySelector(".link-row__url label").hidden = true;
      inp.closest(".link-row__upload").hidden = true;
      const name = row.querySelector("[data-filename]");
      name.textContent = `📄 ${file.name} · ${mb(file.size)}`;
      name.hidden = false;
      // an uploaded file is a download; a guess for the platform from the file name
      const type = row.querySelector("[name='link_type[]']");
      if (!["download", "play", "source"].includes(type.value)) { type.value = "download"; type.dispatchEvent(new Event("change", { bubbles: true })); }
      const label = row.querySelector("[name='link_label[]']");
      const n = file.name.toLowerCase();
      const guess = /\.apk$/.test(n) ? "Android" : /\.swf$/.test(n) ? "Flash" : /\.(exe|msi)$/.test(n) || /win/.test(n) ? "Windows" : /linux|\.appimage$|\.deb$/.test(n) ? "Linux" : /mac|osx|\.dmg$/.test(n) ? "OSX" : "";
      if (guess && !label.value.trim()) { label.value = guess; label.dispatchEvent(new Event("change", { bubbles: true })); }
      upload(row, file, "[name='link_file[]']");
    });
    // removing the row: stop the upload, or take the file out of the waiting folder
    document.addEventListener("click", (e) => {
      const rm = e.target.closest(".link-row__remove");
      const row = rm && rm.closest(".link-row--file");
      if (!row) return;
      if (row.classList.contains("is-busy")) { row.cancelled = true; return; }
      const token = row.querySelector("[name='link_file[]']").value;
      if (token) call("abort", { token }).catch(() => {});
    }, true);
  }

  if (input && tpl) input.addEventListener("change", () => {
    const file = input.files && input.files[0];
    input.value = "";
    if (!file) return;
    if (rowsCount() >= max) { alertRow(`At most ${max} files.`); return; }
    if (maxBytes && file.size > maxBytes) { alertRow(`“${file.name}” is too big (at most ${mb(maxBytes)}). Share a download link instead.`); return; }
    const row = tpl.content.firstElementChild.cloneNode(true);
    row.querySelector("[data-name]").textContent = file.name;
    row.querySelector("[data-size]").textContent = mb(file.size);
    // a guess for the platform from the file name
    const n = file.name.toLowerCase();
    const guess = /\.apk$/.test(n) ? "Android" : /\.swf$/.test(n) ? "Flash" : /\.(exe|msi)$/.test(n) || /win/.test(n) ? "Windows" : /linux|\.appimage$|\.deb$/.test(n) ? "Linux" : /mac|osx|\.dmg$/.test(n) ? "OSX" : "";
    if (guess) row.querySelector("[name='build_label[]']").value = guess;
    rowsEl.appendChild(row);
    upload(row, file);
  });
  function alertRow(text) {
    const p = document.createElement("p");
    p.className = "field-hint build-rows__note";
    p.textContent = text;
    rowsEl.appendChild(p);
    setTimeout(() => p.remove(), 8000);
  }
  // the ★ box fills the hidden field that goes with this file (build_rec[])
  rowsEl.addEventListener("change", (e) => {
    if (!e.target.matches("[data-rec]")) return;
    const row = e.target.closest(".build-row");
    const f = row && row.querySelector("[name='build_rec[]']");
    if (f) f.value = e.target.checked ? "1" : "";
  });
  rowsEl.addEventListener("click", async (e) => {
    const rm = e.target.closest("[data-remove]");
    if (!rm) return;
    const row = rm.closest(".build-row");
    if (row.classList.contains("is-busy")) { row.cancelled = true; return; }
    const token = row.querySelector("[name='build_token[]']").value;
    row.remove();
    if (token) { try { await call("abort", { token }); } catch { /* gone */ } }
  });
})();
