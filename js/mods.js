/* The mods pages (mods.php), looking and working like the games list:
     /mods          the games with pony mods: a game shows when one of its mods passes the filters
     /mods/<game>   its mods
   Search, filters, sort, chips and the filters drawer, over the cards the
   server drew. Each card has data-item (JSON): its title and sort values, and
   "mods": what each of its mods is filtered on (a mod card has one). */
(function () {
  "use strict";
  var form = document.querySelector("[data-mods-page]");
  var grid = form && form.querySelector("[data-mods-grid]");
  if (!grid) return;
  var games = form.dataset.kind === "games";

  var $ = function (sel) { return form.querySelector(sel); };
  var esc = function (s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  };
  var items = Array.prototype.map.call(grid.querySelectorAll("[data-item]"), function (el, i) {
    var d = {};
    try { d = JSON.parse(el.dataset.item); } catch (e) {}
    d.el = el;
    d.order = i; // the server's order: most mods / newest first
    d.mods = d.mods || [];
    d.badge = el.querySelector("[data-mod-count]");
    return d;
  });

  var search = $("[data-mods-search]");
  var sort = $("[data-mods-sort]");
  var nsfw = $("[data-mods-nsfw]");
  var gore = $("[data-mods-gore]");
  var chips = $("[data-mods-chips]");
  var count = $("[data-mods-count]");
  var empty = $("[data-mods-empty]");
  var panel = $("#mods-filter-panel");
  var backdrop = $("[data-mods-backdrop]");
  var openBtn = $("[data-mods-open]");
  var openCount = $("[data-mods-open-count]");
  var LIMIT = 8;

  // the filter options, from the mods (most used first; game versions newest first)
  var facets = {};
  Array.prototype.forEach.call(form.querySelectorAll("[data-options]"), function (box) {
    var key = box.dataset.options;
    var totals = new Map();
    items.forEach(function (it) { it.mods.forEach(function (m) { (m[key] || []).forEach(function (v) { totals.set(v, (totals.get(v) || 0) + 1); }); }); });
    var order = box.dataset.order ? JSON.parse(box.dataset.order) : null; // platforms: like the games
    var values = Array.from(totals.keys()).sort(order
      ? function (a, b) { return (order.indexOf(a) + 1 || 99) - (order.indexOf(b) + 1 || 99); }
      : key === "version"
      ? function (a, b) { return b.localeCompare(a, undefined, { numeric: true }); }
      : function (a, b) { return totals.get(b) - totals.get(a) || a.localeCompare(b); });
    var group = box.closest(".gf__group");
    if (!values.length) { group.hidden = true; return; }
    box.innerHTML = values.map(function (v, i) {
      return '<label class="gf__option" data-value="' + esc(v) + '"' + (i >= LIMIT ? " data-extra hidden" : "") + ">" +
        '<input type="checkbox" value="' + esc(v) + '" /><span class="gf__option-label">' + esc(v) + '</span><span class="gf__option-count"></span></label>';
    }).join("") + (values.length > LIMIT ? '<button type="button" class="gf__more">Show all ' + values.length + "</button>" : "");
    facets[key] = { box: box, group: group, label: box.dataset.label || key, active: new Set() };
    box.addEventListener("change", function (e) {
      var cb = e.target.closest('input[type="checkbox"]');
      if (!cb) return;
      if (cb.checked) facets[key].active.add(cb.value); else facets[key].active.delete(cb.value);
      apply();
    });
    box.addEventListener("click", function (e) {
      var more = e.target.closest(".gf__more");
      if (!more) return;
      var open = more.dataset.open !== "1";
      box.querySelectorAll("[data-extra]").forEach(function (o) { o.hidden = !open; });
      more.dataset.open = open ? "1" : "";
      more.textContent = open ? "Show less" : "Show all " + values.length;
    });
  });
  var keys = Object.keys(facets);

  // does one mod pass the filters (all but `skip`)?
  function modOk(m, skip, words) {
    if (!nsfw.checked && m.nsfw) return false;
    if (!gore.checked && m.gore) return false;
    if (words && words.length && !words.every(function (w) { return m.search.indexOf(w) !== -1; })) return false;
    return keys.every(function (key) {
      var f = facets[key];
      if (key === skip || !f.active.size) return true;
      return (m[key] || []).some(function (v) { return f.active.has(v); });
    });
  }
  function words() { return search.value.trim().toLowerCase().split(/\s+/).filter(Boolean); }
  // the mods of a card that pass; a game's name matching the search counts for all its mods
  function passing(it, skip) {
    var w = words();
    var byName = games && w.length && w.every(function (x) { return it.search.indexOf(x) !== -1; });
    return it.mods.filter(function (m) { return modOk(m, skip, byName ? null : w); });
  }

  var sorters = games ? {
    most: function (a, b) { return b.shown - a.shown || a.order - b.order; },
    az: function (a, b) { return a.title.localeCompare(b.title); },
    newest: function (a, b) { return (b.added || "").localeCompare(a.added || "") || a.order - b.order; },
  } : {
    newest: function (a, b) { return a.order - b.order; },
    oldest: function (a, b) { return b.order - a.order; },
    az: function (a, b) { return a.title.localeCompare(b.title); },
    za: function (a, b) { return b.title.localeCompare(a.title); },
    "release-newest": function (a, b) { return (b.released || "").localeCompare(a.released || "") || a.order - b.order; },
    "release-oldest": function (a, b) { return (a.released || "9999").localeCompare(b.released || "9999") || a.order - b.order; },
  };
  var defaultSort = sort.options[0].value;
  var filtering = function () { return keys.some(function (k) { return facets[k].active.size; }) || nsfw.checked || gore.checked || words().length; };

  function apply() {
    var shown = [];
    items.forEach(function (it) {
      it.shown = passing(it).length;
      if (it.shown) shown.push(it);
      // a game's badge: how many of its mods are like that
      // (without filters: only the mods you'd see, so hidden NSFW / Gore mods aren't counted)
      if (it.badge) it.badge.textContent = filtering() && it.shown !== it.mods.length ? it.shown + " of " + it.mods.length + " mods"
        : it.shown + " mod" + (it.shown === 1 ? "" : "s");
    });
    shown.sort(sorters[sort.value] || sorters[defaultSort]);
    items.forEach(function (it) { it.el.hidden = true; });
    shown.forEach(function (it) { it.el.hidden = false; grid.appendChild(it.el); });
    if (empty) empty.hidden = shown.length > 0;
    grid.hidden = !shown.length;
    var noun = games ? " game" : " mod";
    count.textContent = (shown.length === items.length ? items.length : shown.length + " of " + items.length) + noun + (items.length === 1 ? "" : "s");

    // the counts next to the options: cards you'd get when also ticking that one
    var n = 0;
    keys.forEach(function (key) {
      var f = facets[key];
      var pools = items.map(function (it) { return passing(it, key); });
      f.box.querySelectorAll(".gf__option").forEach(function (label) {
        var v = label.dataset.value;
        var k = pools.filter(function (list) { return list.some(function (m) { return (m[key] || []).indexOf(v) !== -1; }); }).length;
        label.querySelector(".gf__option-count").textContent = k;
        label.classList.toggle("gf__option--empty", k === 0 && !f.active.has(v));
      });
      var gc = f.group.querySelector(".gf__group-count");
      gc.hidden = !f.active.size;
      gc.textContent = f.active.size || "";
      n += f.active.size;
    });
    if (nsfw.checked) n++;
    if (gore.checked) n++;

    var list = [];
    keys.forEach(function (key) {
      facets[key].active.forEach(function (v) { list.push({ key: key, value: v, text: facets[key].label + ": " + v }); });
    });
    if (nsfw.checked) list.push({ key: "nsfw", value: "", text: "NSFW shown" });
    if (gore.checked) list.push({ key: "gore", value: "", text: "Gore shown" });
    chips.innerHTML = list.map(function (c) {
      return '<button type="button" class="active-chip" data-key="' + c.key + '" data-value="' + esc(c.value) + '">' + esc(c.text) +
        '<span class="active-chip__x" aria-hidden="true">×</span><span class="visually-hidden">remove filter</span></button>';
    }).join("");
    form.querySelectorAll("[data-mods-clear]").forEach(function (b) { if (b.closest(".gf__head")) b.hidden = !n && !words().length; });
    openCount.hidden = !n;
    openCount.textContent = n || "";
    remember();
  }

  function clearAll() {
    keys.forEach(function (key) {
      facets[key].active.clear();
      facets[key].box.querySelectorAll("input").forEach(function (cb) { cb.checked = false; });
    });
    var hadWarn = nsfw.checked || gore.checked;
    nsfw.checked = false;
    gore.checked = false;
    if (hadWarn) nsfw.dispatchEvent(new Event("change")); // also saved with the account
    search.value = "";
    apply();
  }

  chips.addEventListener("click", function (e) {
    var chip = e.target.closest(".active-chip");
    if (!chip) return;
    if (chip.dataset.key === "nsfw") { nsfw.checked = false; nsfw.dispatchEvent(new Event("change")); }
    else if (chip.dataset.key === "gore") { gore.checked = false; gore.dispatchEvent(new Event("change")); }
    else {
      var f = facets[chip.dataset.key];
      f.active.delete(chip.dataset.value);
      f.box.querySelectorAll("input").forEach(function (cb) { if (cb.value === chip.dataset.value) cb.checked = false; });
    }
    apply();
  });
  form.querySelectorAll("[data-mods-clear]").forEach(function (b) { b.addEventListener("click", clearAll); });
  search.addEventListener("input", apply);
  sort.addEventListener("change", apply);
  nsfw.addEventListener("change", apply);
  gore.addEventListener("change", apply);
  form.addEventListener("submit", function (e) { e.preventDefault(); });

  // the filters drawer on small screens
  function setOpen(open) {
    panel.classList.toggle("is-open", open);
    if (backdrop) backdrop.classList.toggle("is-open", open);
    document.body.classList.toggle("gf-locked", open);
    openBtn.setAttribute("aria-expanded", String(open));
  }
  openBtn.addEventListener("click", function () { setOpen(true); });
  $("[data-mods-close]").addEventListener("click", function () { setOpen(false); });
  $("[data-mods-apply]").addEventListener("click", function () { setOpen(false); grid.scrollIntoView({ behavior: "smooth", block: "start" }); });
  if (backdrop) backdrop.addEventListener("click", function () { setOpen(false); });
  document.addEventListener("keydown", function (e) { if (e.key === "Escape" && panel.classList.contains("is-open")) setOpen(false); });

  // filters in the address (?q=…&os=Windows&sort=az), so a filtered list can be shared;
  // a game's link on /mods takes the filters along to its own mods list
  function query() {
    var p = new URLSearchParams();
    if (search.value.trim()) p.set("q", search.value.trim());
    keys.forEach(function (key) { facets[key].active.forEach(function (v) { p.append(key, v); }); });
    if (nsfw.checked) p.set("nsfw", "1");
    if (gore.checked) p.set("gore", "1");
    return p;
  }
  function remember() {
    var p = query();
    if (sort.value !== defaultSort) p.set("sort", sort.value);
    var qs = p.toString();
    history.replaceState(null, "", location.pathname + (qs ? "?" + qs : ""));
    if (games) {
      var carry = query();
      carry.delete("q"); // the search was for the game's name
      var cs = carry.toString();
      items.forEach(function (it) {
        var a = it.el.querySelector(".card__link");
        if (a) a.href = a.getAttribute("href").split("?")[0] + (cs ? "?" + cs : "");
      });
    }
  }
  (function restore() {
    var p = new URLSearchParams(location.search);
    // (a logged-in member's saved Show NSFW / Show Gore come checked from the page, mods.php)
    if (p.get("q")) search.value = p.get("q");
    if (p.get("nsfw") === "1") nsfw.checked = true;
    if (p.get("gore") === "1") gore.checked = true;
    if (p.get("sort") && sorters[p.get("sort")]) sort.value = p.get("sort");
    keys.forEach(function (key) {
      p.getAll(key).forEach(function (v) {
        facets[key].box.querySelectorAll("input").forEach(function (cb) { if (cb.value === v) { cb.checked = true; facets[key].active.add(v); } });
      });
    });
  })();
  apply();

  // saved with a logged-in member's account when changed (js/main.js)
  var prefs = window.pgFilterPrefs;
  if (prefs) {
    var keep = function () { prefs.save({ nsfw: nsfw.checked, gore: gore.checked }); };
    nsfw.addEventListener("change", keep);
    gore.addEventListener("change", keep);
  }
})();
