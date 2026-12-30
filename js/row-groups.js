/* Download rows grouped per platform, and dragged into another order within their platform.
   Used by the admin game editor (admin/games.php) and the submit / correction form (submit.php).
   The container says what to group:
     data-group-rows="<row selector>"      e.g. ".dlrow"
     data-group-label="<label input name>" e.g. "dl_label[]"
     data-group-empty="<name>"             the group of rows without a platform
   An empty data-group-label: no platforms, all rows in one list (only dragged; the mods' form). 
   The rows stay inside the form, so they are sent in the order shown. */
(function () {
  "use strict";

  // the same as platform_rank() in inc/bootstrap.php
  function rank(key) {
    const k = String(key || "").trim().toLowerCase();
    if (k === "" || k === "download") return 1000;
    if (k.startsWith("win")) return 0;
    if (k.startsWith("mac") || k.startsWith("osx") || k === "os x") return 1;
    if (k.startsWith("linux")) return 2;
    if (k.startsWith("source")) return 99;
    return 50;
  }

  function setup(box) {
    const rowSel = box.dataset.groupRows;
    const labelName = box.dataset.groupLabel;
    const emptyName = box.dataset.groupEmpty || "No platform yet";
    let busy = false;
    let drag = null;

    const rowsOf = () => Array.from(box.querySelectorAll(rowSel));
    const keyOf = (row) => {
      if (!labelName) return { key: "", name: "" };
      const input = row.querySelector('[name="' + labelName + '"]');
      const v = ((input && input.value) || "").trim();
      return { key: v.toLowerCase(), name: v || emptyName };
    };

    function addHandle(row) {
      if (row.querySelector(":scope > .rowdrag")) return;
      const h = document.createElement("button");
      h.type = "button";
      h.className = "rowdrag";
      h.title = "Drag to change the order";
      h.setAttribute("aria-label", "Drag to change the order");
      h.textContent = "⠿";
      row.classList.add("has-rowdrag");
      row.prepend(h);
    }

    function regroup() {
      if (busy) return; // moving a focused box fires "change" (blur) in the middle of it
      busy = true;
      const groups = new Map();
      rowsOf().forEach((row) => {
        const k = keyOf(row);
        if (!groups.has(k.key)) groups.set(k.key, { name: k.name, rows: [] });
        groups.get(k.key).rows.push(row);
      });
      // the platforms in a fixed order: Windows, Mac, Linux, the others, Source code; rows without a platform last
      if (labelName) {
        const sorted = Array.from(groups.entries()).map((e, i) => [e, i])
          .sort((a, b) => (rank(a[0][0]) - rank(b[0][0])) || (a[1] - b[1])).map((x) => x[0]);
        groups.clear();
        sorted.forEach(([k, g]) => groups.set(k, g));
      }
      const old = new Map(Array.from(box.querySelectorAll(":scope > .rowgroup")).map((g) => [g.dataset.group, g]));
      groups.forEach((g, key) => {
        let el = old.get(key);
        old.delete(key);
        if (!el) {
          el = document.createElement("div");
          el.className = "rowgroup";
          el.dataset.group = key;
          const head = document.createElement("div");
          head.className = "rowgroup__head";
          el.appendChild(head);
        }
        el.querySelector(".rowgroup__head").textContent = g.name + " (" + g.rows.length + ")";
        el.querySelector(".rowgroup__head").hidden = !labelName; // one list without platforms: no heading
        g.rows.forEach((row) => { addHandle(row); el.appendChild(row); });
        box.appendChild(el);
      });
      old.forEach((el) => el.remove());
      obs.takeRecords();
      busy = false;
    }

    // a row added or removed (＋ / remove), or its platform changed: group again
    const isRow = (n) => n.nodeType === 1 && n.matches(rowSel);
    const obs = new MutationObserver((records) => {
      if (busy || drag) return;
      if (records.some((r) => Array.from(r.addedNodes).some(isRow) || Array.from(r.removedNodes).some(isRow))) regroup();
    });
    obs.observe(box, { childList: true, subtree: true });
    box.addEventListener("change", (e) => {
      if (labelName && e.target.name === labelName) setTimeout(regroup, 0);
    });

    // dragging by the ⠿ handle (mouse, pen or finger), only between rows of the same platform
    box.addEventListener("pointerdown", (e) => {
      const h = e.target.closest(".rowdrag");
      if (!h || e.button > 0) return;
      e.preventDefault();
      drag = h.closest(rowSel);
      drag.classList.add("is-dragging");
      h.setPointerCapture(e.pointerId);
    });
    box.addEventListener("pointermove", (e) => {
      if (!drag) return;
      // near the top or bottom of the window: scroll along (the rows are tall)
      if (e.clientY < 70) window.scrollBy(0, -18); else if (e.clientY > window.innerHeight - 70) window.scrollBy(0, 18);
      const siblings = Array.from(drag.parentNode.children).filter((n) => n !== drag && n.matches(rowSel));
      const before = siblings.find((n) => { const b = n.getBoundingClientRect(); return e.clientY < b.top + b.height / 2; });
      if (before) { if (drag.nextElementSibling !== before) drag.parentNode.insertBefore(drag, before); }
      else if (siblings.length && drag !== drag.parentNode.lastElementChild) drag.parentNode.appendChild(drag);
    });
    const stop = () => {
      if (!drag) return;
      drag.classList.remove("is-dragging");
      drag = null;
      box.dispatchEvent(new Event("input", { bubbles: true })); // "unsaved changes"
    };
    box.addEventListener("pointerup", stop);
    box.addEventListener("pointercancel", stop);

    regroup();
  }

  function init() { document.querySelectorAll("[data-group-rows]").forEach(setup); }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();

// The rows' list fields (link_url[] …) in one field "_packed": a game with many downloads has more fields than
// PHP takes (max_input_vars, usually 1000; the rest is dropped without a word). See post_unpack() in inc/bootstrap.php.
window.ponyPackRows = function (data) {
  const packed = {};
  for (const [k, v] of Array.from(data.entries())) {
    if (k.endsWith("]") && typeof v === "string") (packed[k] = packed[k] || []).push(v);
  }
  Object.keys(packed).forEach((k) => data.delete(k));
  data.append("_packed", JSON.stringify(packed));
};
