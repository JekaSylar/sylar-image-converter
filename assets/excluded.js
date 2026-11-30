(function () {
  "use strict";

  const root = document.querySelector("[data-excluded]");
  if (!root || !window.syic) return;

  const { t, post, format } = window.syic;
  const all = root.querySelector("[data-excluded-all]");
  const remove = root.querySelector("[data-excluded-remove]");
  const counter = root.querySelector("[data-excluded-count]");
  const boxes = Array.from(root.querySelectorAll("[data-excluded-select]"));
  let busy = false;

  async function run(button, action, values) {
    if (busy) return;
    busy = true;
    button.disabled = true;
    try {
      const result = await post(action, values);
      // For example, why an original could not be restored.
      if (result && result.message) window.alert(result.message);
      window.location.reload();
    } catch (error) {
      window.alert(error.message);
      button.disabled = false;
      busy = false;
    }
  }

  const id = (element) => element.closest("[data-id]").dataset.id;

  function sync() {
    const selected = boxes.filter((box) => box.checked).length;
    all.checked = selected > 0 && selected === boxes.length;
    all.indeterminate = selected > 0 && selected < boxes.length;
    remove.disabled = busy || !selected;
    counter.textContent = selected ? format(t.selected, selected) : "";
  }

  if (all) {
    all.addEventListener("change", () => {
      boxes.forEach((box) => (box.checked = all.checked));
      sync();
    });
    boxes.forEach((box) => box.addEventListener("change", sync));
    remove.addEventListener("click", () => {
      const ids = boxes.filter((box) => box.checked).map(id);
      if (ids.length && window.confirm(t.confirmInclude)) run(remove, "exclude", { ids: ids.join(",") });
    });
    sync(); // The browser can restore the selection after a reload.
  }

  root.querySelectorAll("[data-excluded-one]").forEach((button) => {
    button.addEventListener("click", () => run(button, "exclude", { ids: id(button) }));
  });
  root.querySelectorAll("[data-excluded-restore]").forEach((button) => {
    button.addEventListener("click", () => {
      if (window.confirm(t.confirmRest)) run(button, "image", { id: id(button), task: "restore" });
    });
  });

  const add = root.querySelector("[data-excluded-add]");
  let frame = null;
  add.addEventListener("click", () => {
    if (!frame) {
      frame = window.wp.media({
        title: t.chooseTitle,
        button: { text: t.chooseButton },
        library: { type: "image" },
        multiple: "add",
      });
      frame.on("select", () => {
        const ids = frame
          .state()
          .get("selection")
          .map((image) => image.id);
        if (ids.length) run(add, "exclude", { ids: ids.join(","), exclude: 1 });
      });
    }
    frame.open();
  });
})();
