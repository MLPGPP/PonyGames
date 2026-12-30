/* A box that holds a list, comma between (tags, characters, languages of a version): the browser's
   suggestions offer the next item, keeping what is typed before it. Boxes: <input data-multi-list="<datalist id>">.
   Used by the admin game editor and the submit / correction form. */
(function () {
  "use strict";
  var live = null;
  function liveList() {
    if (!live) {
      live = document.createElement("datalist");
      live.id = "multi-list-live";
      document.body.appendChild(live);
    }
    return live;
  }
  function suggest(input) {
    var src = document.getElementById(input.dataset.multiList);
    if (!src) return;
    var v = input.value;
    var cut = v.lastIndexOf(",");
    var before = cut >= 0 ? v.slice(0, cut + 1).replace(/\s*$/, " ") : "";
    var typed = (cut >= 0 ? v.slice(cut + 1) : v).trim().toLowerCase();
    var chosen = {};
    before.split(",").forEach(function (x) { x = x.trim().toLowerCase(); if (x) chosen[x] = true; });
    var list = liveList();
    list.textContent = "";
    var n = 0;
    Array.prototype.forEach.call(src.options, function (o) {
      var item = o.value;
      var low = item.toLowerCase();
      if (n >= 150 || chosen[low] || (typed && low.indexOf(typed) === -1)) return;
      var opt = document.createElement("option");
      opt.value = before + item;
      list.appendChild(opt);
      n++;
    });
    input.setAttribute("list", list.id);
  }
  document.addEventListener("focusin", function (e) {
    if (e.target.matches && e.target.matches("input[data-multi-list]")) suggest(e.target);
  });
  document.addEventListener("input", function (e) {
    if (e.target.matches && e.target.matches("input[data-multi-list]")) suggest(e.target);
  });
})();
