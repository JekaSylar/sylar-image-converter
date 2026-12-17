(function () {
  "use strict";

  const data = window.syicData;
  if (!data) return;

  const t = data.i18n;
  const load = data.load;
  let running = false;

  const format = (text, ...values) => text.replace(/%(\d)\$s/g, (match, index) => values[index - 1]);
  const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

  async function post(action, values = {}) {
    const body = new FormData();
    body.append("action", `syic_${action}`);
    body.append("nonce", data.nonce);
    Object.entries(values).forEach(([key, value]) => {
      if (Array.isArray(value)) value.forEach((item) => body.append(`${key}[]`, item));
      else body.append(key, value);
    });

    let status = 0;
    let json = null;
    try {
      const response = await fetch(data.ajaxUrl, { method: "POST", body, credentials: "same-origin" });
      status = response.status;
      json = await response.json();
    } catch (error) {
      json = null;
    }

    if (!json || typeof json.success === "undefined") {
      const error = new Error(status && status !== 200 ? `${t.error} (HTTP ${status})` : t.error);
      error.unfinished = true;
      error.status = status;
      throw error;
    }
    if (!json.success) throw new Error((json.data && json.data.message) || t.error);
    if (json.data && json.data.nonce) data.nonce = json.data.nonce;
    return json.data;
  }

  // Also used by the scripts of the Schedule, Exclusions and Backups tabs.
  window.syic = { data, t, post, format };

  // Decides how long to wait after each image. The load settings can change while a task is running.
  function createPacer() {
    const settings = () => load;
    let sinceBreak = 0;
    let count = 0;
    let sum = 0;

    return {
      next(took, failures) {
        const { batch_size: size, batch_pause: pause, image_delay: delay } = settings();
        let seconds = delay;
        if (took > 5) seconds = Math.max(seconds, Math.min(took, 60));
        if (failures) seconds = Math.max(seconds, failures * 15);
        count += 1;
        sum += took + seconds;

        sinceBreak += 1;
        if (size && sinceBreak >= size) {
          sinceBreak = 0;
          seconds = Math.max(seconds, pause);
        }
        return seconds;
      },
      left(steps) {
        if (count < 3 || !steps) return "";
        const { batch_size: size, batch_pause: pause } = settings();
        const breaks = size ? Math.floor((sinceBreak + steps - 1) / size) : 0;
        const minutes = Math.max(1, Math.round(((sum / count) * steps + breaks * pause) / 60));
        return minutes < 60
          ? format(t.leftMinutes, minutes)
          : format(t.leftHours, Math.floor(minutes / 60), minutes % 60);
      },
    };
  }

  // Waits with a countdown until the time is over or isStopped() returns true.
  async function rest(seconds, isStopped, show) {
    const end = Date.now() + seconds * 1000;
    while (!isStopped() && Date.now() < end) {
      if (seconds >= 5) show(format(t.resting, Math.ceil((end - Date.now()) / 1000)));
      await wait(Math.min(500, Math.max(0, end - Date.now())));
    }
  }

  const progressText = (done, total) => format(t.progress, done, total, Math.floor((done / total) * 100));

  window.addEventListener("beforeunload", (event) => {
    if (!running) return;
    event.preventDefault();
    event.returnValue = "";
  });

  // Keeps the screen on, so that the computer does not fall asleep during a long task (HTTPS only).
  let wakeLock = null;
  async function keepAwake() {
    try {
      if (running && !wakeLock && navigator.wakeLock && document.visibilityState === "visible") {
        wakeLock = await navigator.wakeLock.request("screen");
        wakeLock.addEventListener("release", () => (wakeLock = null));
      }
      if (!running && wakeLock) await wakeLock.release();
    } catch (error) {
      // Not supported or refused by the browser: the task works without it.
    }
  }
  document.addEventListener("visibilitychange", keepAwake);

  /* Panel of one image. */

  // The media window saves and redraws its fields on every change, which would reset the panel options.
  document.addEventListener(
    "change",
    (event) => {
      const panel = event.target.closest && event.target.closest(".syic-panel");
      if (!panel) return;
      event.stopPropagation();

      if (event.target.dataset.field === "format") {
        const quality = panel.querySelector('[data-field="quality"]');
        quality.value = event.target.selectedOptions[0].dataset.quality;
      }
    },
    true
  );

  // ok: the task succeeded; failed: the request itself failed.
  async function runPanel(panel, task) {
    const id = panel.dataset.id;
    const values = { id, task };
    panel.querySelectorAll("[data-field]").forEach((field) => {
      values[field.dataset.field] = field.value;
    });

    const message = panel.querySelector(".syic-message");
    const spinner = panel.querySelector(".spinner");
    const buttons = panel.querySelectorAll("button");
    buttons.forEach((item) => (item.disabled = true));
    spinner.classList.add("is-active");
    message.classList.remove("syic-error");
    message.textContent = t.working;

    try {
      const result = await post("image", values);
      const holder = document.createElement("div");
      holder.innerHTML = result.html;
      if (holder.firstElementChild) panel.replaceWith(holder.firstElementChild);

      // Refresh the file name and URL shown in the media window.
      if (result.changed && window.wp && window.wp.media && window.wp.media.attachment) {
        window.wp.media.attachment(id).fetch();
      }
      return { ok: !result.error, failed: false };
    } catch (error) {
      buttons.forEach((item) => (item.disabled = false));
      spinner.classList.remove("is-active");
      message.classList.add("syic-error");
      message.textContent = error.message;
      return { ok: false, failed: true };
    }
  }

  document.addEventListener("click", (event) => {
    const button = event.target.closest && event.target.closest("[data-syic]");
    if (!button) return;

    const task = button.dataset.syic;
    if (task === "convert" && !window.confirm(data.noCopy ? `${t.confirmOne}\n\n${t.confirmNoCopy}` : t.confirmOne)) return;
    if (task === "restore" && !window.confirm(t.confirmRest)) return;
    runPanel(button.closest(".syic-panel"), task);
  });

  /* Bulk actions in the media list. */

  async function runSelected(form, task) {
    const panels = Array.from(form.querySelectorAll('tbody input[name="media[]"]:checked'))
      .map((box) => box.closest("tr").querySelector(".syic-panel"))
      .filter((panel) => panel && panel.querySelector(`[data-syic="${task}"]`))
      .filter((panel) => task !== "convert" || !panel.hasAttribute("data-manual"));
    if (!panels.length) {
      window.alert(t.nothing);
      return;
    }

    let question = task === "restore" ? t.confirmRestAll : t.confirmSelected;
    if (task === "convert" && data.noCopy) question += `\n\n${t.confirmNoCopy}`;
    if (!window.confirm(`${format(t.count, panels.length)}\n\n${question}`)) return;

    const old = document.getElementById("syic-selected");
    if (old) old.remove();
    const notice = document.createElement("div");
    const text = document.createElement("p");
    const bar = document.createElement("progress");
    const stop = document.createElement("button");
    let stopped = false;
    notice.id = "syic-selected";
    notice.className = "notice notice-info";
    text.setAttribute("role", "status");
    bar.max = panels.length;
    stop.type = "button";
    stop.className = "button button-small";
    stop.textContent = t.stop;
    stop.addEventListener("click", () => {
      stopped = true;
      stop.disabled = true;
    });
    notice.append(text, bar, stop);
    form.before(notice);
    notice.scrollIntoView({ block: "center" });

    const pacer = createPacer();
    let done = 0;
    let errors = 0;
    let failures = 0;
    const progress = () => {
      const left = pacer.left(panels.length - done);
      return `${progressText(done, panels.length)}${left ? ` · ${left}` : ""} · ${format(t.sumErrors, errors)}`;
    };

    running = true;
    keepAwake();
    text.textContent = t.working;
    for (const panel of panels) {
      if (stopped) break;
      const started = Date.now();
      const result = await runPanel(panel, task);
      done += 1;
      failures = result.failed ? failures + 1 : 0;
      if (!result.ok) errors += 1;
      bar.value = done;
      const seconds = pacer.next((Date.now() - started) / 1000, failures);
      text.textContent = progress();
      if (failures >= 5) break;
      if (done < panels.length) {
        await rest(
          seconds,
          () => stopped,
          (left) => (text.textContent = `${progress()} · ${left}`)
        );
      }
    }
    running = false;
    keepAwake();
    stop.remove();
    notice.classList.replace("notice-info", errors ? "notice-warning" : "notice-success");
    text.textContent = `${failures >= 5 ? t.tooMany : stopped ? t.stopped : t.done} ${progress()}`;
  }

  const list = document.getElementById("posts-filter");
  if (list && document.querySelector(".column-syic")) {
    list.addEventListener("submit", (event) => {
      const id = event.submitter && event.submitter.id;
      if (id !== "doaction" && id !== "doaction2") return;

      const select = document.getElementById(id === "doaction" ? "bulk-action-selector-top" : "bulk-action-selector-bottom");
      const task = { syic_convert: "convert", syic_restore: "restore" }[select && select.value];
      if (!task) return;

      event.preventDefault();
      if (!running) runSelected(list, task);
    });
  }

  /* Plugin page. */

  document.querySelectorAll("[data-syic-page]").forEach((button) => {
    button.addEventListener("click", async () => {
      const action = button.dataset.syicPage;
      if (running) return;
      if (action === "allow_excluded" && !window.confirm(t.confirmAllow)) return;

      const label = button.textContent;
      button.disabled = true;
      button.textContent = t.working;
      try {
        await post(action);
        window.location.reload();
      } catch (error) {
        button.disabled = false;
        button.textContent = label;
        window.alert(error.message);
      }
    });
  });

  const loadFields = document.querySelectorAll("[data-load]");
  const loadMessage = document.querySelector("[data-load-message]");
  loadFields.forEach((field) => {
    field.addEventListener("change", async () => {
      const key = field.dataset.load;
      const value = parseInt(field.value, 10);
      field.value = Number.isNaN(value) ? load[key] : Math.max(0, Math.min(Number(field.max), value));
      load[key] = Number(field.value);

      loadMessage.classList.remove("syic-error");
      loadMessage.textContent = t.working;
      try {
        await post("save_load", { [key]: load[key] });
        loadMessage.textContent = `✔ ${t.saved}`;
      } catch (error) {
        loadMessage.classList.add("syic-error");
        loadMessage.textContent = error.message;
      }
    });
  });

  // Settings: shows the chosen format next to each source and what the server supports.
  const target = document.getElementById("syic-format");
  if (target) {
    const showTarget = () => {
      const name = target.selectedOptions[0].dataset.name;
      document.querySelectorAll("[data-target-name]").forEach((item) => (item.textContent = name));
      document.querySelectorAll("[data-works]").forEach((row) => {
        const works = row.dataset.works.split(" ").includes(target.value);
        const box = row.querySelector("input");
        row.hidden = row.dataset.source === target.value;
        row.querySelector("[data-unsupported]").hidden = works;
        box.disabled = !works && !box.checked;
      });
    };
    target.addEventListener("change", showTarget);
    showTarget(); // The browser can restore the selected format after a reload.
  }

  const root = document.querySelector("[data-runner]");
  if (!root) return;

  const $ = (name) => root.querySelector(`[data-bulk="${name}"]`);
  const summaries = { convert: t.sumConvert, test: t.sumTest, restore: t.sumRestore, delete: t.sumDelete };
  const questions = { convert: t.confirmBulk, restore: t.confirmRestAll, delete: t.confirmDelete };
  let failed = { task: "", ids: [] };
  let paused = false;
  let stopped = false;

  function bytes(value) {
    const units = data.units;
    let index = 0;
    while (value >= 1024 && index < units.length - 1) {
      value /= 1024;
      index += 1;
    }
    return `${value.toFixed(index ? 1 : 0)} ${units[index]}`;
  }

  function setRunning(state) {
    running = state;
    root.querySelectorAll("[data-run]").forEach((button) => (button.disabled = state));
    document.querySelectorAll("[data-syic-page]").forEach((button) => (button.disabled = state));
    if ($("all")) $("all").disabled = state;
    $("retry").hidden = state || !failed.ids.length;
    $("retry").textContent = format(t.retry, failed.ids.length);
    $("pause").hidden = !state;
    $("stop").hidden = !state;
    $("pause").textContent = t.pause;
    $("spinner").classList.toggle("is-active", state);
    keepAwake();
  }

  function addRow(item) {
    const row = document.createElement("tr");
    const name = document.createElement("td");
    const sizes = document.createElement("td");
    const message = document.createElement("td");
    if (item.edit) {
      const link = document.createElement("a");
      link.href = item.edit;
      link.target = "_blank";
      link.rel = "noopener";
      link.textContent = item.title;
      name.append(link);
    } else {
      name.textContent = item.title;
    }
    sizes.textContent = item.sizes || "";
    message.textContent = item.message;
    if (item.status === "error") message.className = "syic-error";
    row.append(name, sizes, message);
    $("rows").prepend(row);
    while ($("rows").children.length > 300) $("rows").lastElementChild.remove();
  }

  async function refreshStats() {
    try {
      const stats = await post("stats");
      document.querySelectorAll("[data-stat]").forEach((item) => {
        item.textContent = stats[item.dataset.stat];
      });
    } catch (error) {
      // The numbers will be correct after the page is reloaded.
    }
  }

  // Processes one image, or a group of images when backups are deleted.
  async function step(task, ids, extra, total) {
    if (task === "delete") {
      const result = await post("delete_backups", { ids: ids.join(",") });
      total.good += result.deleted;
      total.errors += result.failed.length;
      total.saved += result.freed;
      result.failed.forEach((item) => {
        failed.ids.push(item.id);
        addRow(item);
      });
      return;
    }

    const item = await post("process", { id: ids[0], task, ...extra });
    if (item.status === "error") {
      total.errors += 1;
      failed.ids.push(ids[0]);
    } else if (item.status === "skipped") {
      total.skipped += 1;
    } else {
      total.good += 1;
    }
    total.disk += item.disk;
    total.saved += item.saved;
    addRow(item);
  }

  // Images with errors have no sizes, so only the checked images are used for the calculation.
  function showEstimate(total, done, all) {
    const checked = total.good + total.skipped;
    if (!checked || !total.disk) return;

    const exact = done === all;
    const scale = exact ? 1 : all / done;
    $("estimate").textContent = format(
      exact ? t.exact : t.estimate,
      all,
      bytes(total.disk * scale),
      bytes((total.disk - total.saved) * scale),
      bytes(total.saved * scale),
      Math.round((total.saved / total.disk) * 100)
    );
    $("estimate").hidden = false;
  }

  async function run(task, card, retryIds = null) {
    if (running) return;

    paused = false;
    stopped = false;
    failed = { task, ids: [] };
    setRunning(true);
    if (card) card.after($("progress"));
    $("progress").hidden = false;
    $("rows").textContent = "";
    $("summary").textContent = "";
    $("estimate").hidden = true;
    $("status").textContent = t.preparing;
    $("bar").removeAttribute("value"); // Shows a moving bar until the number of images is known.
    $("progress").scrollIntoView({ block: "nearest" });

    const total = { good: 0, skipped: 0, errors: 0, disk: 0, saved: 0 };
    const extra = task === "restore" && $("exclude").checked ? { exclude: 1 } : {};
    const size = task === "delete" ? 10 : 1;
    const pacer = createPacer(); // Deleting thousands of folders without breaks can stop a weak server too.
    let failures = 0;
    let done = 0;

    try {
      let queue = { ids: retryIds, total: retryIds ? retryIds.length : 0 };
      if (!retryIds) {
        const values = { task };
        if (task === "convert" || task === "restore") values.year = $("year").value;
        if (task === "restore" && $("job")) values.job = $("job").value;
        if (task === "convert") values.folder = $("folder").value;
        if (task === "test") values.sample = $("sample").value || 30;
        if (task === "test" && $("all").checked) values.all = 1;
        queue = await post("queue", values);
      }

      const ids = queue.ids;
      $("bar").value = 0;
      if (!ids.length) {
        $("status").textContent = t.nothing;
        setRunning(false);
        return;
      }

      if (questions[task]) {
        let question = questions[task];
        if (task === "convert" && data.noCopy) question += `\n\n${t.confirmNoCopy}`;
        if (!window.confirm(`${format(t.count, ids.length)}\n\n${question}`)) {
          $("progress").hidden = true;
          if (retryIds) failed.ids = retryIds;
          setRunning(false);
          return;
        }
      }
      $("bar").max = ids.length;
      $("status").textContent = progressText(0, ids.length);

      for (let i = 0; i < ids.length && !stopped; i += size) {
        while (paused && !stopped) await wait(300);
        if (stopped) break;

        const part = ids.slice(i, i + size);
        const started = Date.now();
        try {
          await step(task, part, extra, total);
          failures = 0;
        } catch (error) {
          failures += 1;
          total.errors += part.length;
          failed.ids.push(...part);
          addRow({ title: part.map((id) => `#${id}`).join(", "), status: "error", message: error.message });
          if (error.unfinished && task !== "delete") {
            await post("report", { id: part[0], task, status: error.status }).catch(() => {});
          }
        }
        done += part.length;

        const seconds = pacer.next((Date.now() - started) / 1000, failures);
        const left = pacer.left(Math.ceil((ids.length - done) / size));
        const progress = progressText(done, ids.length) + (left ? ` · ${left}` : "");

        $("bar").value = done;
        $("status").textContent = progress + (paused ? ` · ${t.paused}` : "");
        $("summary").textContent = format(summaries[task], total.good, total.skipped, total.errors, bytes(total.saved));
        if (task === "test" && (done >= 5 || done === ids.length)) showEstimate(total, done, queue.total);

        if (failures >= 5) throw new Error(t.tooMany);

        if (done < ids.length) {
          await rest(
            seconds,
            () => stopped,
            (text) => ($("status").textContent = `${progress} · ${text}`)
          );
          if (paused && !stopped) $("status").textContent = `${progress} · ${t.paused}`;
        }
      }

      const finished = done === ids.length;
      $("status").textContent = !finished ? t.stopped : task === "test" ? t.doneTest : t.done;
      if (task === "test" && done) showEstimate(total, done, queue.total);
    } catch (error) {
      $("bar").value = done;
      $("status").textContent = error.message;
    }

    if (task === "test") failed.ids = []; // Repeating only the failed images would give a wrong forecast.
    setRunning(false);
    refreshStats();
  }

  root.querySelectorAll("[data-run]").forEach((button) => {
    button.addEventListener("click", () => run(button.dataset.run, button.closest(".syic-card")));
  });
  $("retry").addEventListener("click", () => run(failed.task, null, failed.ids));

  if ($("all")) {
    const toggleSample = () => ($("sample").disabled = $("all").checked);
    $("all").addEventListener("change", toggleSample);
    toggleSample(); // The browser can restore the checkbox after a reload.
  }

  $("stop").addEventListener("click", () => {
    stopped = true;
  });
  $("pause").addEventListener("click", () => {
    paused = !paused;
    $("pause").textContent = paused ? t.resume : t.pause;
    $("spinner").classList.toggle("is-active", !paused);
  });
})();
