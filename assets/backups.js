(function () {
  "use strict";

  const root = document.querySelector("[data-cleaner]");
  if (!root || !window.syic) return;

  const { post, t } = window.syic;
  const status = root.querySelector("[data-cleaner-status]");
  const message = root.querySelector("[data-cleaner-message]");
  const field = (name) => root.querySelector(`[data-cleaner-field="${name}"]`);
  const button = (op) => root.querySelector(`[data-cleaner-op="${op}"]`);

  async function act(op) {
    if (op === "all" && !window.confirm(t.confirmCleanAll)) return;

    const values = { op };
    if (op === "save") ["from", "to", "portion"].forEach((name) => (values[name] = field(name).value));

    const buttons = root.querySelectorAll("button");
    buttons.forEach((item) => (item.disabled = true));
    message.classList.remove("syic-error");
    message.textContent = op === "now" ? t.deleting : t.working;
    try {
      const result = await post("cleaner", values);
      status.innerHTML = result.html; // Escaped on the server.
      message.textContent = result.message;
      button("all").hidden = result.all;
      button("cancel").hidden = !result.all;
      document.querySelectorAll("[data-stat]").forEach((item) => {
        if (result.stats[item.dataset.stat] !== undefined) item.textContent = result.stats[item.dataset.stat];
      });
    } catch (error) {
      message.textContent = error.message;
      message.classList.add("syic-error");
    }
    buttons.forEach((item) => (item.disabled = false));
  }

  root.addEventListener("click", (event) => {
    const target = event.target.closest("[data-cleaner-op]");
    if (target) act(target.dataset.cleanerOp);
  });
})();
