(function () {
  "use strict";

  function serialize(form) {
    return Array.from(new FormData(form).entries())
      .map(function (entry) {
        var value = entry[1];
        return entry[0] + "=" + (typeof value === "string" ? value : "");
      })
      .join("&");
  }

  document.querySelectorAll(".settings-form-card").forEach(function (form) {
    var footer = form.querySelector(".settings-action-footer");
    if (!footer) return;

    var indicator = document.createElement("span");
    indicator.className = "settings-unsaved";
    indicator.setAttribute("aria-live", "polite");
    indicator.textContent = "Unsaved changes";
    indicator.hidden = true;
    footer.prepend(indicator);

    var baseline = serialize(form);

    function update() {
      indicator.hidden = serialize(form) === baseline;
    }

    form.addEventListener("input", update);
    form.addEventListener("change", update);
    form.addEventListener("submit", function () {
      indicator.hidden = true;
    });
    form.addEventListener("reset", function () {
      window.requestAnimationFrame(update);
    });
  });
})();
