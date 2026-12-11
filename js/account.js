/* Account page: edit or delete your reviews and discussion messages (js/post-tools.js). */
(function () {
  "use strict";
  var box = document.getElementById("your-posts");
  if (!box || !window.PGPostTools) return;

  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function bump(sel, delta) {
    var el = document.querySelector(sel);
    if (el) { var n = Math.max(0, (Number(el.textContent) || 0) + delta); el.textContent = n || (sel === "[data-my-total]" ? "0" : ""); }
  }

  window.PGPostTools(box, {
    bodySelector: ".my-post__body",
    onSaved: function (el, p) {
      el.querySelector(".my-post__body").innerHTML = esc(p.body).replace(/\n/g, "<br>");
      var stars = el.querySelector(".my-post__stars");
      if (stars && p.rating) {
        stars.setAttribute("aria-label", p.rating + " out of 5 stars");
        stars.innerHTML = "★".repeat(p.rating) + '<span class="is-off">' + "★".repeat(5 - p.rating) + "</span>";
      }
      var meta = el.querySelector(".my-post__meta");
      if (meta && meta.textContent.indexOf("edited") === -1) {
        var hidden = meta.querySelector(".my-post__hidden");
        var edited = document.createTextNode(" · edited");
        if (hidden) meta.insertBefore(edited, hidden.previousSibling || hidden); else meta.appendChild(edited);
      }
    },
    onDeleted: function (el, d) {
      var kind = d.kind === "review" ? "review" : "comment";
      bump('[data-my-count="' + kind + '"]', -1);
      bump("[data-my-total]", -1);
      setTimeout(function () {
        var col = document.querySelector('[data-my-count="' + kind + '"]').closest(".my-posts__col");
        if (!col.querySelector("[data-post]")) {
          var empty = col.querySelector("[data-my-empty]");
          if (empty) empty.hidden = false;
        }
      }, 300);
    },
  });
})();

/* Settings → Profile picture: after choosing a picture, crop it yourself.
   Drag to move, slider or mouse wheel to zoom; the round frame is what others
   see. Saved as a 512×512 PNG in place of the chosen file, then sent. Without
   JavaScript the server takes the middle square. */
(function () {
  "use strict";
  var form = document.querySelector("#picture form[enctype]");
  if (!form || !window.DataTransfer) return;
  var input = form.querySelector('input[type="file"]');
  var S = 280; // the frame on screen
  var OUT = 512; // the saved picture

  var dlg = document.createElement("div");
  dlg.className = "avatar-crop";
  dlg.hidden = true;
  dlg.innerHTML =
    '<div class="avatar-crop__box" role="dialog" aria-modal="true" aria-labelledby="avatar-crop-title">' +
    '<h2 class="avatar-crop__title" id="avatar-crop-title">Crop your picture</h2>' +
    '<p class="avatar-crop__help">Drag the picture to move it, zoom with the slider or your mouse wheel.</p>' +
    '<div class="avatar-crop__stage" style="width:' + S + "px;height:" + S + 'px"><img alt="" draggable="false"></div>' +
    '<label class="avatar-crop__zoom"><span aria-hidden="true">－</span><input type="range" min="1" max="5" step="0.01" value="1" aria-label="Zoom"><span aria-hidden="true">＋</span></label>' +
    '<div class="avatar-crop__actions"><button type="button" class="btn btn--ghost" data-cancel>Cancel</button>' +
    '<button type="button" class="btn btn--accent" data-save>Save picture</button></div></div>';
  document.body.appendChild(dlg);
  var img = dlg.querySelector("img");
  var stage = dlg.querySelector(".avatar-crop__stage");
  var zoom = dlg.querySelector('input[type="range"]');
  var st = { w: 0, h: 0, base: 1, z: 1, x: 0, y: 0 }; // x, y: where the picture's top left is in the frame
  var url = null;

  function k() { return st.base * st.z; }
  function clamp() {
    var w = st.w * k(), h = st.h * k();
    st.x = Math.min(0, Math.max(S - w, st.x));
    st.y = Math.min(0, Math.max(S - h, st.y));
  }
  function draw() {
    clamp();
    img.style.width = st.w * k() + "px";
    img.style.height = st.h * k() + "px";
    img.style.transform = "translate(" + st.x + "px," + st.y + "px)";
  }
  function setZoom(z, cx, cy) {
    // zoom around a point in the frame (the middle by default)
    cx = cx == null ? S / 2 : cx;
    cy = cy == null ? S / 2 : cy;
    var old = k();
    st.z = Math.min(5, Math.max(1, z));
    var f = k() / old;
    st.x = cx - (cx - st.x) * f;
    st.y = cy - (cy - st.y) * f;
    zoom.value = st.z;
    draw();
  }
  function close(clear) {
    dlg.hidden = true;
    if (url) { URL.revokeObjectURL(url); url = null; }
    if (clear) input.value = "";
    input.focus();
  }

  input.addEventListener("change", function () {
    var file = input.files && input.files[0];
    if (!file || !/^image\//.test(file.type)) return;
    url = URL.createObjectURL(file);
    img.onload = function () {
      st.w = img.naturalWidth;
      st.h = img.naturalHeight;
      st.base = S / Math.min(st.w, st.h); // the picture always fills the frame
      st.z = 1;
      st.x = (S - st.w * st.base) / 2;
      st.y = (S - st.h * st.base) / 2;
      zoom.value = 1;
      dlg.hidden = false;
      draw();
      dlg.querySelector("[data-save]").focus();
    };
    img.onerror = function () { close(false); }; // can't show it here: the server takes the middle
    img.src = url;
  });

  var drag = null;
  stage.addEventListener("pointerdown", function (e) {
    e.preventDefault();
    stage.setPointerCapture(e.pointerId);
    drag = { x: e.clientX - st.x, y: e.clientY - st.y };
  });
  stage.addEventListener("pointermove", function (e) {
    if (!drag) return;
    st.x = e.clientX - drag.x;
    st.y = e.clientY - drag.y;
    draw();
  });
  stage.addEventListener("pointerup", function () { drag = null; });
  stage.addEventListener("pointercancel", function () { drag = null; });
  stage.addEventListener("wheel", function (e) {
    e.preventDefault();
    var r = stage.getBoundingClientRect();
    setZoom(st.z * (e.deltaY < 0 ? 1.1 : 1 / 1.1), e.clientX - r.left, e.clientY - r.top);
  }, { passive: false });
  zoom.addEventListener("input", function () { setZoom(Number(zoom.value)); });
  stage.addEventListener("keydown", function (e) {
    var step = { ArrowLeft: [10, 0], ArrowRight: [-10, 0], ArrowUp: [0, 10], ArrowDown: [0, -10] }[e.key];
    if (!step) return;
    e.preventDefault();
    st.x += step[0];
    st.y += step[1];
    draw();
  });
  stage.tabIndex = 0;
  dlg.addEventListener("keydown", function (e) { if (e.key === "Escape") close(true); });
  dlg.querySelector("[data-cancel]").addEventListener("click", function () { close(true); });

  dlg.querySelector("[data-save]").addEventListener("click", function () {
    var canvas = document.createElement("canvas");
    canvas.width = canvas.height = OUT;
    var side = S / k();
    canvas.getContext("2d").drawImage(img, -st.x / k(), -st.y / k(), side, side, 0, 0, OUT, OUT);
    canvas.toBlob(function (blob) {
      if (!blob) { close(false); return; } // send the picture as it is
      var dt = new DataTransfer();
      dt.items.add(new File([blob], "avatar.png", { type: "image/png" }));
      input.files = dt.files;
      dlg.hidden = true;
      if (url) { URL.revokeObjectURL(url); url = null; }
      var btn = form.querySelector(".btn--accent");
      if (btn) { btn.disabled = true; btn.textContent = "Saving…"; }
      form.submit();
    }, "image/png");
  });
})();
