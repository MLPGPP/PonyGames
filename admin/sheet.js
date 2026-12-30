/* Admin → Compare with the sheet (admin/sheet.php). A file of its own: the admin's
   Content-Security-Policy doesn't run scripts written in the page. */
"use strict";
// per field: the game's box ticks or unticks all its fields; a field ticked ticks the game, none: the game is unticked
document.addEventListener("change", (e) => {
  const t = e.target;
  if (t.matches("[data-game]")) document.querySelectorAll('[data-field-of="' + CSS.escape(t.dataset.game) + '"]').forEach((b) => { b.checked = t.checked; });
  if (t.matches("[data-field-of]")) {
    const game = document.querySelector('[data-game="' + CSS.escape(t.dataset.fieldOf) + '"]');
    if (game) game.checked = [...document.querySelectorAll('[data-field-of="' + CSS.escape(t.dataset.fieldOf) + '"]')].some((b) => b.checked);
  }
  if (t.matches("[data-check-all]")) document.querySelectorAll("[data-field-of]").forEach((b) => { b.checked = t.checked; });
});
// "Compare all rows": → / ← copy one side's box to the other; a changed box is marked
const markChanged = (box) => {
  box.classList.toggle("changed", box.value.trim() !== (box.dataset.was || "").trim());
  const n = document.querySelectorAll(".rowdiff textarea.changed").length;
  const out = document.querySelector("[data-changed-count]");
  if (out) out.textContent = n ? n + " box" + (n === 1 ? "" : "es") + " changed" : "";
};
document.addEventListener("click", (e) => {
  const b = e.target.closest("[data-copy-to]");
  if (!b) return;
  const to = document.querySelector('textarea[name="' + b.dataset.copyTo + '[' + CSS.escape(b.dataset.key) + ']"]');
  const from = document.querySelector('textarea[name="' + (b.dataset.copyTo === "w" ? "s" : "w") + '[' + CSS.escape(b.dataset.key) + ']"]');
  if (to && from) { to.value = from.value; markChanged(to); }
});
document.addEventListener("input", (e) => { if (e.target.matches(".rowdiff textarea")) markChanged(e.target); });
// only the changed boxes are sent (PHP takes at most ~1000 fields per form)
document.addEventListener("submit", (e) => {
  e.target.querySelectorAll(".rowdiff textarea").forEach((box) => { if (box.value.trim() === (box.dataset.was || "").trim()) box.disabled = true; });
});

// "Compare all rows", one game at a time: the list of games goes to the chosen one
document.querySelectorAll("select[data-go]").forEach((sel) => {
  sel.addEventListener("change", () => { if (sel.value) location.href = sel.value; });
});
