/* Admin → Notify → Popup on the site: fields per kind, and the previews (js/popup.js). */
(function () {
  "use strict";
  var form = document.querySelector("[data-popup-form]");

  // the fields for what it promotes: a game, a link, or nothing
  function kind() {
    var r = form && form.querySelector("[name=p_kind]:checked");
    return r ? r.value : "game";
  }
  function syncKind() {
    if (!form) return;
    var k = kind();
    form.querySelectorAll("[data-popup-for]").forEach(function (el) {
      el.hidden = el.getAttribute("data-popup-for").split(" ").indexOf(k) === -1;
    });
  }
  if (form) {
    form.addEventListener("change", function (e) { if (e.target.name === "p_kind") syncKind(); });
    syncKind();
  }

  // what the form would show, for the preview
  function fromForm() {
    var v = function (n) { var el = form.querySelector("[name=" + n + "]"); return el ? el.value.trim() : ""; };
    var k = kind();
    var p = { title: v("p_title"), body: v("p_body"), button: v("p_button"), url: "", image: "", external: false, host: "", game: "" };
    if (k === "game") {
      var text = v("p_game");
      var opt = Array.prototype.find.call(document.querySelectorAll("#popup-games option"), function (o) { return o.value === text; });
      if (!opt) {
        var id = (text.match(/^\s*(\d+)/) || [])[1];
        if (id) opt = Array.prototype.find.call(document.querySelectorAll("#popup-games option"), function (o) { return o.value.indexOf(id + " — ") === 0; });
      }
      if (!opt) { alert("Pick the game from the list first."); return null; }
      p.game = opt.value.replace(/^\d+ — /, "");
      p.title = p.title || p.game;
      p.url = opt.getAttribute("data-path");
      p.image = opt.getAttribute("data-thumb") || "";
      p.button = p.button || "View the game";
    } else if (k === "link") {
      p.url = v("p_link");
      p.external = /^https?:\/\//i.test(p.url);
      try { p.host = p.external ? new URL(p.url).hostname.replace(/^www\./, "") : ""; } catch (e) { p.host = ""; }
      p.button = p.button || (p.external ? "Have a look" : "Take me there");
    }
    if (!p.title) { alert("Give it a title first."); return null; }
    // its own picture: a new upload, a picture link, or the one it has
    var file = form.querySelector("[name=p_image]").files[0];
    var drop = form.querySelector("[name=p_image_drop]");
    var current = form.querySelector("fieldset img");
    if (file) p.image = URL.createObjectURL(file);
    else if (v("p_image_url")) p.image = v("p_image_url");
    else if (current && !(drop && drop.checked)) p.image = current.getAttribute("src");
    return p;
  }

  document.addEventListener("click", function (e) {
    var b = e.target.closest("[data-popup-preview]");
    if (b && window.pgPopup) {
      try { window.pgPopup.show(JSON.parse(b.getAttribute("data-popup-preview")), true); } catch (err) { /* broken data */ }
      return;
    }
    if (e.target.closest("[data-popup-preview-form]") && window.pgPopup && form) {
      var p = fromForm();
      // blob: pictures aren't allowed by safeUrl(); for the preview it's this page's own file
      if (p) {
        var blob = p.image.indexOf("blob:") === 0 ? p.image : "";
        if (blob) p.image = "";
        window.pgPopup.show(p, true);
        if (blob) {
          var media = document.createElement("div");
          media.className = "pg-popup__media";
          media.innerHTML = '<img class="pg-popup__blur" alt=""><img class="pg-popup__img" alt="">';
          media.querySelectorAll("img").forEach(function (i) { i.src = blob; });
          var box = document.querySelector(".pg-popup__box");
          if (box) box.insertBefore(media, box.querySelector(".pg-popup__kicker"));
        }
      }
    }
  });
})();
