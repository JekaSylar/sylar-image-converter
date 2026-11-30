(function () {
  "use strict";

  if (!window.syic) return;
  const { data, t, post, format } = window.syic;

  /* Tasks and cron. */

  const schedule = document.querySelector("[data-schedule]");
  if (schedule) {
    const jobs = schedule.querySelector("[data-jobs]");
    const cron = schedule.querySelector("[data-cron]");
    const message = schedule.querySelector("[data-schedule-message]");
    const result = schedule.querySelector("[data-cron-result]");
    const shown = { jobs: "", cron: "" };
    let busy = false;

    // Replaces the content only if it has changed, and keeps the keyboard focus on the same control.
    function show(target, key, html) {
      if (html === undefined || html === shown[key]) return;
      shown[key] = html;

      const active = target.contains(document.activeElement) ? document.activeElement : null;
      const job = active && active.closest("[data-job]");
      const focus = job && (active.dataset.jobAction ? `[data-job-action="${active.dataset.jobAction}"]` : `a[href="${active.getAttribute("href")}"]`);
      target.innerHTML = html;
      const next = focus && target.querySelector(`[data-job="${job.dataset.job}"] ${focus}`);
      if (next) next.focus();
    }

    function update(state) {
      show(jobs, "jobs", state.jobs);
      show(cron, "cron", state.cron);
    }

    function report(text, error = false) {
      message.textContent = text;
      message.classList.toggle("syic-error", error);
    }

    const questions = {
      run: t.confirmRun,
      trial: format(t.confirmTrial, data.trial),
      cancel: t.confirmCancel,
      delete: t.confirmRemove,
    };

    jobs.addEventListener("click", async (event) => {
      const button = event.target.closest("[data-job-action]");
      if (!button || busy) return;

      const task = button.dataset.jobAction;
      let question = questions[task];
      if (question && data.noCopy && (task === "run" || task === "trial")) question += `\n\n${t.confirmNoCopy}`;
      if (question && !window.confirm(question)) return;

      busy = true;
      button.disabled = true;
      report(t.working);
      try {
        const state = await post("job_action", { job: button.closest("[data-job]").dataset.job, task });
        update(state);
        report(state.message);
      } catch (error) {
        report(error.message, true);
      }
      button.disabled = false;
      busy = false;
      refresh();
    });

    async function refresh() {
      if (busy || document.hidden) return;
      try {
        const state = await post("schedule");
        if (!busy) update(state);
      } catch (error) {
        // The next refresh will try again.
      }
    }
    window.setInterval(refresh, 10000);
    document.addEventListener("visibilitychange", refresh);

    schedule.querySelector("[data-cron-check]").addEventListener("click", async (event) => {
      const button = event.currentTarget;
      button.disabled = true;
      result.textContent = t.checking;
      try {
        const state = await post("cron_check");
        update(state);
        result.innerHTML = state.result;
      } catch (error) {
        result.textContent = error.message;
      }
      button.disabled = false;
    });

    schedule.querySelectorAll("[data-copy]").forEach((button) => {
      const label = button.textContent;
      button.addEventListener("click", async () => {
        const code = button.parentElement.querySelector("code");
        try {
          await navigator.clipboard.writeText(code.textContent);
        } catch (error) {
          // The clipboard needs HTTPS. Select the text, so that it can be copied with the keyboard.
          window.getSelection().selectAllChildren(code);
          if (!document.execCommand("copy")) return;
        }
        button.textContent = t.copied;
        window.setTimeout(() => (button.textContent = label), 2000);
      });
    });
  }

  /* Task form. */

  const form = document.querySelector("[data-job-form]");
  if (!form) return;

  const tree = form.querySelector("[data-tree]");
  const counter = form.querySelector("[data-job-count]");
  const formMessage = form.querySelector("[data-form-message]");
  const folders = Array.from(form.querySelectorAll('[name="folders"]'));
  const sources = Array.from(form.querySelectorAll('[name="sources"]'));
  let timer = 0;
  let request = 0;

  function values() {
    const all = { folders: [], sources: [] };
    new FormData(form).forEach((value, key) => {
      if (Array.isArray(all[key])) all[key].push(value);
      else all[key] = value;
    });
    return all;
  }

  // A year is selected if all its months are, and half-selected if only some of them are.
  function syncTree() {
    tree.hidden = form.elements.scope.value !== "folders";
    tree.querySelectorAll("[data-tree-group]").forEach((group) => {
      const all = group.querySelector("[data-tree-all]");
      if (!all) return;
      const boxes = Array.from(group.querySelectorAll('[name="folders"]'));
      const checked = boxes.filter((box) => box.checked).length;
      all.checked = checked === boxes.length;
      all.indeterminate = checked > 0 && checked < boxes.length;
    });
  }

  function syncSources() {
    const target = form.elements.format.value;
    sources.forEach((box) => {
      const works = box.dataset.formats.split(" ").includes(target);
      box.disabled = !works;
      box.closest("label").querySelector("[data-recompress]").hidden = box.value !== target;
    });
  }

  function showCounts(counts) {
    folders.forEach((box) => {
      box.closest("label").querySelector("[data-folder-count]").textContent = `(${counts[box.value] || 0})`;
    });
    tree.querySelectorAll("[data-tree-sum]").forEach((item) => {
      const boxes = Array.from(item.closest("[data-tree-group]").querySelectorAll('[name="folders"]'));
      item.textContent = `(${boxes.reduce((sum, box) => sum + (counts[box.value] || 0), 0)})`;
    });
  }

  async function count() {
    request += 1;
    const current = request;
    const selected = values();
    counter.classList.remove("syic-advice-error");
    counter.textContent = t.counting;

    // The numbers next to the folders are needed before any folder is selected.
    const choosing = selected.scope === "folders" && !selected.folders.length;
    try {
      const answer = await post("job_count", choosing ? { ...selected, scope: "all" } : selected);
      if (current !== request) return;
      showCounts(answer.folders);
      counter.textContent = choosing ? format(t.count, 0) : answer.text;
    } catch (error) {
      if (current !== request) return;
      counter.classList.add("syic-advice-error");
      counter.textContent = error.message;
    }
  }

  form.addEventListener("change", (event) => {
    const field = event.target;
    if (field.matches("[data-tree-all]")) {
      field
        .closest("[data-tree-group]")
        .querySelectorAll('[name="folders"]')
        .forEach((box) => (box.checked = field.checked));
    }
    if (field.name === "format") {
      form.elements.quality.value = field.selectedOptions[0].dataset.quality;
      syncSources();
    }
    syncTree();

    window.clearTimeout(timer);
    timer = window.setTimeout(count, 400);
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const edit = Number(form.dataset.edit);
    let question = edit ? t.confirmJobEdit : t.confirmJob;
    if (data.noCopy) question += `\n\n${t.confirmNoCopy}`;
    formMessage.textContent = "";
    if (!window.confirm(question)) return;

    const button = form.querySelector('[type="submit"]');
    button.disabled = true;
    try {
      const answer = await post("job_save", { ...values(), job: edit });
      // The address can differ only in its #fragment, and then the page would not be reloaded.
      window.location.href = answer.url;
      if (!edit) window.location.reload();
    } catch (error) {
      formMessage.textContent = error.message;
      button.disabled = false;
    }
  });

  syncSources();
  syncTree();
  count();
})();
