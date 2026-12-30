/* submit.php?mod and ?mod-fix: submit a pony mod, or correct one that's listed.
   Sent to api/submit.php as kind=mod / modedit; pictures use js/shot-editor.js.
   The mods (with their fields as the form uses them, mod_form_values()) come in the form's data-mods.
   Uses escapeHtml() from main.js. */
(function () {
  "use strict";

  const form = document.getElementById("mod-form");
  if (!form) return;
  const mode = form.dataset.mode; // "mod" or "modfix"
  const fix = mode === "modfix";
  let mods = [];
  try { mods = JSON.parse(form.dataset.mods || "[]"); } catch (e) { mods = []; }
  const msg = document.getElementById("submit-msg");
  const sendBtn = form.querySelector(".submit-actions__send");
  const rowsEl = document.getElementById("link-rows");
  const rowTpl = document.getElementById("link-row");

  /* ---------- links ---------- */
  // what a download runs on (inc/mods.php MOD_OS)
  const OS_NAMES = { windows: "Windows", web: "Web", flash: "Flash", linux: "Linux", osx: "OSX", android: "Android", ios: "iOS", vr: "VR", source: "Source code" };
  function addLink(link) {
    const row = rowTpl.content.firstElementChild.cloneNode(true);
    if (link) {
      row.querySelector("select").value = link.type || "download";
      row.querySelector("[name='link_url[]']").value = link.url || "";
      row.querySelector("[name='link_label[]']").value = link.label || "";
      const ver = row.querySelector("[name='link_version[]']");
      if (ver) ver.value = link.version || "";
      // the version's own info (status, tags, description…)
      Object.entries(link.info || {}).forEach(([k, val]) => {
        const box = row.querySelector(`[name='link_mi_${k}[]']`);
        if (box) { box.value = val; row.querySelector("[data-link-more]").open = true; }
      });
      const os = row.querySelector("[name='link_os[]']");
      if (os && (link.platforms || []).length) {
        os.value = link.platforms.map((k) => OS_NAMES[k] || k).join(", ");
        row.querySelector("[data-link-more]").open = true;
      }
      // a build in the pony game archive: its address (and archive number) isn't for visitors, it stays as it is
      const archived = /^https?:\/\/games\.mare\.by\/m\/(\d+)\/?$/i.exec(link.url || "");
      if (archived) {
        const box = row.querySelector(".link-row__url");
        box.hidden = true;
        const tag = document.createElement("span");
        tag.className = "link-row__archived";
        tag.textContent = "📦 File in the pony game archive";
        tag.dataset.build = archived[1];
        box.after(tag);
      }
    }
    row.dataset.kind = row.querySelector("select").value; // a mod page link has no ⬆ File (css)
    rowsEl.appendChild(row);
    return row;
  }
  rowsEl.addEventListener("change", (e) => {
    if (e.target.matches("[name='link_type[]']")) e.target.closest(".link-row").dataset.kind = e.target.value;
  });
  // the archive builds' file names in place of "File in the pony game archive" (api/build-names.php)
  async function fillArchiveNames(kind) {
    const tags = Array.from(rowsEl.querySelectorAll(".link-row__archived[data-build]"));
    if (!tags.length) return;
    try {
      const res = await fetch(`/api/build-names.php?${kind}=${[...new Set(tags.map((t) => t.dataset.build))].join(",")}`);
      const files = res.ok ? (await res.json()).files || {} : {};
      const mb = (n) => (n >= 1073741824 ? `${(n / 1073741824).toFixed(1)} GB` : `${(n / 1048576).toFixed(n < 10485760 ? 1 : 0)} MB`);
      tags.forEach((t) => {
        const f = files[t.dataset.build];
        if (!f) return;
        // a long name is cut short, the size always shows
        t.textContent = "";
        const nm = document.createElement("span");
        nm.className = "link-row__archived-name";
        nm.textContent = `📦 ${f.name}`;
        t.appendChild(nm);
        if (f.size) { const sz = document.createElement("span"); sz.className = "link-row__archived-size"; sz.textContent = mb(f.size); t.appendChild(sz); }
        t.title = `${f.name} (in the pony game archive)`;
      });
    } catch { /* keeps the plain text */ }
  }
  document.getElementById("add-link").addEventListener("click", () => {
    addLink().querySelector("[name='link_url[]']").focus();
  });
  rowsEl.addEventListener("click", (e) => {
    const rm = e.target.closest(".link-row__remove");
    if (!rm) return;
    rm.closest(".link-row").remove();
    if (!rowsEl.querySelector(".link-row")) addLink();
  });
  const linksHint = form.querySelector("[data-links-required]");
  if (linksHint) linksHint.hidden = fix;

  /* ---------- pictures ---------- */
  const drop = document.getElementById("drop-zone");
  const shotsMsg = document.getElementById("shots-msg");
  let editor = null;
  function startEditor(tiles) {
    document.getElementById("shot-grid").innerHTML = "";
    editor = window.PGShotEditor({
      grid: document.getElementById("shot-grid"),
      add: drop,
      tiles,
      maxNew: 12, // SUBMIT_MAX_IMAGES in inc/submissions.php
      maxBytes: 5 * 1024 * 1024,
      labels: { managed: () => "", shared: "" },
      onChange: () => {
        shotsMsg.textContent = "";
        drop.closest(".submit-card").classList.remove("has-error");
      },
      onMessage: (text) => {
        shotsMsg.textContent = text || "";
        shotsMsg.className = "post-form__msg" + (text ? " is-error" : "");
      },
    });
  }

  /* ---------- messages ---------- */
  function showMsg(text, kind) {
    msg.textContent = text || "";
    msg.className = "post-form__msg" + (kind === "error" ? " is-error" : kind === "ok" ? " is-ok" : "");
  }
  function markField(name) {
    form.querySelectorAll(".has-error").forEach((el) => el.classList.remove("has-error"));
    if (!name) return;
    const target = name === "links" ? rowsEl : name === "images" ? document.getElementById("shot-grid") : form.querySelector(`[name="${name}"]`);
    if (!target) return;
    const box = target.closest(".post-form__field") || (name === "images" ? target.closest(".submit-card") : target);
    box.classList.add("has-error");
    target.scrollIntoView({ behavior: "smooth", block: "center" });
    const focusable = target.matches("input,select,textarea") ? target : target.querySelector("input,select,textarea");
    focusable?.focus({ preventScroll: true });
  }

  /* ---------- corrections: pick a mod and fill in its info ---------- */
  function setChecks(name, values) {
    const set = new Set(values || []);
    form.querySelectorAll(`[name="${name}[]"]`).forEach((cb) => (cb.checked = set.has(cb.value)));
  }
  function fillFrom(m) {
    const v = m.values || {};
    const f = form.elements;
    f.mod.value = m.id;
    ["title", "base", "status", "distributing", "gameVersion", "requires", "releaseDate", "shortDescription", "fullDescription", "install"].forEach((k) => {
      if (f[k]) f[k].value = v[k] || "";
    });
    f.authors.value = (v.authors || []).join(", ");
    setChecks("platforms", v.platforms);
    setChecks("characters", v.characters);
    setChecks("warnings", v.warnings);
    // tags: the ones with a chip are ticked, the rest go in "More tags"
    const chips = new Set(Array.from(form.querySelectorAll("[name='tags[]']")).map((cb) => cb.value));
    setChecks("tags", (v.tags || []).filter((t) => chips.has(t)));
    f.tags_more.value = (v.tags || []).filter((t) => !chips.has(t)).join(", ");
    f.videos.value = (v.videos || []).join("\n");
    rowsEl.innerHTML = "";
    ((v.links || []).length ? v.links : [null]).forEach(addLink);
    fillArchiveNames("mods");
    document.getElementById("picked-mod").innerHTML = `
      <img class="picked-game__thumb" src="${escapeHtml(m.image || "")}" alt="" />
      <div class="picked-game__text">
        <p class="picked-game__kicker">You're fixing</p>
        <p class="picked-game__title">${escapeHtml(m.title)}</p>
        <p class="picked-game__by">${escapeHtml(m.base)} mod${m.authors ? " · by " + escapeHtml(m.authors) : ""}</p>
        <p class="picked-game__links"><a href="${escapeHtml(m.path)}" target="_blank" rel="noopener">View its page</a> · <a href="/submit?mod-fix">Pick another mod</a></p>
      </div>`;
    startEditor((m.shots || []).map((s) => ({ path: s.path, managed: s.managed })));
  }

  function initPicker() {
    const picker = document.getElementById("mod-picker");
    const search = document.getElementById("mod-picker-search");
    const results = document.getElementById("mod-picker-results");
    const pre = mods.find((m) => String(m.id) === form.dataset.edit);
    if (pre) {
      fillFrom(pre);
      form.hidden = false;
    } else {
      picker.hidden = false;
      search?.focus();
    }
    function render() {
      const q = search.value.trim().toLowerCase();
      const hits = mods.filter((m) => !q || `${m.title} ${m.base} ${m.authors}`.toLowerCase().includes(q)).slice(0, 15);
      results.innerHTML = hits.length
        ? hits
            .map(
              (m) => `<li role="option"><button type="button" class="game-picker__hit" data-id="${m.id}">
                <img src="${escapeHtml(m.image || "")}" alt="" loading="lazy" />
                <span><strong>${escapeHtml(m.title)}</strong><small>${escapeHtml(m.base)} mod${m.authors ? " · " + escapeHtml(m.authors) : ""}</small></span>
              </button></li>`
            )
            .join("")
        : `<li class="game-picker__none">No mods found. Is it missing from the site? <a href="/submit?mod">Submit it as a new mod</a>.</li>`;
    }
    search?.addEventListener("input", render);
    if (!pre) render(); // there are few mods: show them all right away
    results?.addEventListener("click", (e) => {
      const b = e.target.closest("[data-id]");
      if (!b) return;
      const m = mods.find((x) => String(x.id) === b.dataset.id);
      if (!m) return;
      fillFrom(m);
      picker.hidden = true;
      form.hidden = false;
      history.replaceState(null, "", `/submit?mod-fix=${m.id}`);
      form.querySelector("[name=note]").focus();
    });
  }

  if (fix) initPicker();
  else {
    addLink();
    startEditor([]);
  }

  /* ---------- send ---------- */
  form.addEventListener("submit", (e) => {
    e.preventDefault();
    markField(null);
    const f = form.elements;
    const fail = (text, field) => {
      showMsg(text, "error");
      markField(field);
    };
    // a link, or an uploaded file
    const hasLink = Array.from(form.querySelectorAll("[name='link_url[]'], [name='build_token[]'], [name='link_file[]']")).some((i) => i.value.trim());
    if (!f.title.value.trim()) return fail("Please fill in the name of the mod.", "title");
    if (!f.base.value.trim()) return fail("Please fill in which game the mod is for.", "base");
    if (f.releaseDate.value && !/^\d{4}(-\d{2}(-\d{2})?)?$/.test(f.releaseDate.value.trim())) {
      return fail("Please write the release date like 2014, 2014-05 or 2014-05-21.", "releaseDate");
    }
    if (!fix) {
      if (!f.fullDescription.value.trim()) return fail("Please tell us a bit about the mod.", "fullDescription");
      if (!hasLink) return fail("Please add a link where the mod can be downloaded, or upload its file.", "links");
    }
    const bad = Array.from(form.querySelectorAll("[name='link_url[]']")).find((i) => i.value.trim() && !/^https?:\/\/\S+\.\S+$/i.test(i.value.trim()));
    if (bad) {
      showMsg("This link should start with https://", "error");
      bad.closest(".post-form__field").classList.add("has-error");
      bad.focus();
      return;
    }

    if (window.pgBuildsBusy && window.pgBuildsBusy()) {
      showMsg("Your mod files are still uploading: send the form when they're done.", "error");
      return;
    }
    const data = new FormData(form);
    if (window.ponyPackRows) window.ponyPackRows(data);
    let uploading = false;
    if (editor && (!fix || editor.isChanged())) {
      if (fix && !editor.count()) return fail("Please keep at least one picture.", "images");
      const r = editor.result();
      r.files.forEach((file) => data.append("images[]", file, file.name));
      if (fix) data.set("shots_order", JSON.stringify(r.order));
      uploading = r.files.length > 0;
    }
    sendBtn.disabled = true;
    showMsg(uploading ? "Uploading…" : "Sending…");
    fetch("/api/submit.php", {
      method: "POST",
      credentials: "same-origin",
      headers: { "X-Requested-With": "pony-games" },
      body: data,
    })
      .then((res) =>
        res
          .json()
          .catch(() => ({ error: res.status === 413 ? "That was too much to upload at once. Try fewer or smaller pictures." : "" }))
          .then((d) => {
            if (!res.ok) {
              const err = new Error(d.error || "Something went wrong. Please try again.");
              err.field = d.field;
              throw err;
            }
          })
      )
      .then(() => {
        form.hidden = true;
        document.getElementById("mod-picker")?.setAttribute("hidden", "");
        const done = document.getElementById("submit-done");
        done.querySelector("[data-done-text]").textContent = fix
          ? "Your correction is in. A moderator will check it and update the mod."
          : "Your mod is in the queue. A moderator will check it and add it to the mods.";
        done.hidden = false;
        done.focus();
        window.scrollTo({ top: 0, behavior: "smooth" });
      })
      .catch((err) => {
        fail(err.message, err.field);
        sendBtn.disabled = false;
      });
  });
})();
