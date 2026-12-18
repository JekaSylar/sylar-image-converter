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
    const values = { op };
    if (op === "all") {
      const limit = parseInt(field("limit").value, 10) || 0;
      const question = limit > 0 ? t.confirmCleanSome.replace("%s", limit.toLocaleString()) : t.confirmCleanAll;
      if (!window.confirm(question)) return;
      values.limit = limit;
    }
    if (op === "save") ["from", "to", "portion"].forEach((name) => (values[name] = field(name).value));

    const buttons = root.querySelectorAll("button");
    buttons.forEach((item) => (item.disabled = true));
    message.classList.remove("syic-error");
    message.textContent = op === "now" ? t.deleting : t.working;
    try {
      const result = await post("cleaner", values);
      status.innerHTML = result.html; // Escaped on the server.
      message.textContent = result.message;
      root.querySelectorAll("[data-cleaner-start]").forEach((item) => (item.hidden = result.all));
      button("cancel").hidden = !result.all;
      if (op === "all") field("limit").value = "";
      root.querySelector("[data-cleaner-hint]").textContent = result.hint;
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

(function () {
  "use strict";

  const root = document.querySelector("[data-archive]");
  if (!root || !window.syic) return;

  const { post, t, format } = window.syic;
  const status = root.querySelector("[data-archive-status]");
  const message = root.querySelector("[data-archive-message]");
  let working = false;
  let stopped = false;

  const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

  function show(result, busy) {
    status.innerHTML = result.html; // Escaped on the server.
    root.querySelectorAll("[data-archive-op]").forEach((button) => {
      if (button.dataset.archiveOp === "stop") button.hidden = !busy;
      else button.disabled = busy;
    });
  }

  async function act(op) {
    if (op === "stop") {
      stopped = true;
      return;
    }
    if (op === "delete" && !window.confirm(t.confirmArchiveDelete)) return;

    working = true;
    stopped = false;
    message.classList.remove("syic-error");
    message.textContent = t.working;
    try {
      let result = await post("archive", { op });
      show(result, result.status === "working");
      while (result.status === "working" && !stopped) {
        message.textContent = format(t.archiveProgress, result.done, result.total);
        await wait(1000); // A short break for the server between the steps.
        result = await post("archive", { op: "step" });
        show(result, result.status === "working" && !stopped);
      }
      show(result, false);
      message.textContent = result.status === "done" ? t.done : result.status === "working" ? t.stopped : "";
    } catch (error) {
      message.textContent = error.message;
      message.classList.add("syic-error");
      root.querySelectorAll("[data-archive-op]").forEach((button) => {
        if (button.dataset.archiveOp === "stop") button.hidden = true;
        else button.disabled = false;
      });
    }
    working = false;
  }

  root.addEventListener("click", (event) => {
    const target = event.target.closest("[data-archive-op]");
    if (target) act(target.dataset.archiveOp);
  });

  window.addEventListener("beforeunload", (event) => {
    if (!working) return;
    event.preventDefault();
    event.returnValue = "";
  });
})();
