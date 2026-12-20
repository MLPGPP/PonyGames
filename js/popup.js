/* Popup ("message of the day") on the site: promotes a game or anything else (inc/popups.php).
   Asks /api/popup.php which popup to show; how often (once, once a day, once per visit,
   every page) is kept in this browser. The admin uses pgPopup.show() for its preview. */
(function () {
  "use strict";

  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);
  }
  function safeUrl(u) {
    u = String(u || "");
    return /^https?:\/\//i.test(u) || (u.charAt(0) === "/" && u.charAt(1) !== "/") ? u : "";
  }
  function count(p, what) {
    try {
      fetch("/api/popup.php", {
        method: "POST", credentials: "same-origin", keepalive: true,
        headers: { "Content-Type": "application/json", "X-Requested-With": "pony-games" },
        body: JSON.stringify({ id: p.id, what: what }),
      }).catch(() => {});
    } catch (e) { /* not counted */ }
  }

  let open = null;
  function close() {
    if (!open) return;
    const { el, before } = open;
    open = null;
    el.classList.remove("is-open");
    document.removeEventListener("keydown", onKey);
    setTimeout(() => el.remove(), 250);
    if (before && before.focus) before.focus();
  }
  function onKey(e) {
    if (e.key === "Escape") close();
    if (e.key === "Tab" && open) {
      // keep the focus inside the popup
      const f = open.el.querySelectorAll("a[href], button");
      if (!f.length) return;
      const first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
  }

  /** Shows popup p ({title, body, image, url, button, external, host, game}); preview: nothing counted */
  function show(p, preview) {
    if (open) close();
    const url = safeUrl(p.url);
    const img = safeUrl(p.image);
    const tag = p.game ? "Featured game" : p.external && p.host ? "Check it out · " + p.host : "News";
    const el = document.createElement("div");
    el.className = "pg-popup";
    const tags = (p.tags || []).map((t) => '<span class="pg-popup__tag' + (t.genre ? " pg-popup__tag--genre" : "") + '">' + esc(t.label) + "</span>").join("");
    el.innerHTML =
      '<div class="pg-popup__box" role="dialog" aria-modal="true" aria-labelledby="pg-popup-title" tabindex="-1">' +
      '<button type="button" class="pg-popup__x" data-popup-close aria-label="Close">&times;</button>' +
      (img ? '<div class="pg-popup__media"><img class="pg-popup__blur" src="' + esc(img) + '" alt="" aria-hidden="true"><img class="pg-popup__img" src="' + esc(img) + '" alt=""></div>' : "") +
      '<span class="pg-popup__kicker">' + (p.game ? "★ " : "") + esc(tag) + "</span>" +
      '<h2 class="pg-popup__title" id="pg-popup-title">' + esc(p.title) + "</h2>" +
      (p.authors && p.authors.length ? '<p class="pg-popup__by">By <strong>' + esc(p.authors.join(", ")) + "</strong></p>" : "") +
      (tags ? '<div class="pg-popup__tags">' + tags + "</div>" : "") +
      (p.body ? '<p class="pg-popup__body">' + esc(p.body).replace(/\n/g, "<br>") + "</p>" : "") +
      '<div class="pg-popup__actions">' +
      (url ? '<a class="btn btn--accent pg-popup__btn pg-popup__btn--go" href="' + esc(url) + '"' + (p.external ? ' target="_blank" rel="noopener"' : "") + ">" + esc(p.button || "Have a look") + "</a>" : "") +
      '<button type="button" class="btn btn--ghost pg-popup__btn pg-popup__btn--later" data-popup-close>' + (url ? "Maybe later" : "Close") + "</button>" +
      "</div></div>";
    el.addEventListener("click", (e) => {
      if (e.target === el || e.target.closest("[data-popup-close]")) { e.preventDefault(); close(); return; }
      if (e.target.closest(".pg-popup__btn--go")) {
        if (preview) { e.preventDefault(); return; }
        count(p, "click");
        close();
      }
    });
    // a picture that doesn't load: no empty black box
    const pic = el.querySelector(".pg-popup__img");
    if (pic) pic.addEventListener("error", () => { const m = el.querySelector(".pg-popup__media"); if (m) m.remove(); });
    open = { el: el, before: document.activeElement };
    document.body.appendChild(el);
    document.addEventListener("keydown", onKey);
    requestAnimationFrame(() => requestAnimationFrame(() => el.classList.add("is-open")));
    // the focus on the box itself (for Tab and Esc), not on a button: no focus ring around it
    setTimeout(() => el.querySelector(".pg-popup__box").focus({ preventScroll: true }), 50);
  }

  function today() {
    const d = new Date();
    return d.getFullYear() + "-" + (d.getMonth() + 1) + "-" + d.getDate(); // the visitor's own day
  }
  /** May popup p show now in this browser? (once, once a day, once per visit, every page) */
  function storeOf(p) {
    return p.show === "visit" ? sessionStorage : localStorage;
  }
  function due(p) {
    if (p.show === "always") return true;
    try {
      const seen = storeOf(p).getItem("pg-popup-" + p.id + "-" + p.version);
      return p.show === "daily" ? seen !== today() : !seen;
    } catch (e) {
      return false; // no storage: it would come back on every page
    }
  }
  /** Notes that popup p was shown */
  function mark(p) {
    if (p.show === "always") return;
    try { storeOf(p).setItem("pg-popup-" + p.id + "-" + p.version, p.show === "daily" ? today() : "1"); } catch (e) { /* not kept */ }
  }

  window.pgPopup = { show: show, close: close };

  // on the site (not in the admin's preview): ask which popup to show, a moment after the page is there
  const me = document.currentScript;
  if (me && me.hasAttribute("data-preview-only")) return;
  function start() {
    fetch("/api/popup.php", { credentials: "same-origin", headers: { Accept: "application/json" } })
      .then((r) => (r.ok ? r.json() : null))
      .then((d) => {
        const p = d && d.popup;
        if (!p || !due(p)) return;
        setTimeout(() => {
          if (document.querySelector("dialog[open], .lightbox.is-open")) return; // something else is open
          show(p, false);
          mark(p);
          count(p, "view");
        }, 900);
      })
      .catch(() => {});
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start);
  else start();
})();
