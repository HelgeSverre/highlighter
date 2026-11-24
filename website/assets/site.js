// Everything on the site works without this file. It adds: the copy buttons, the token
// marks on the home page, and form results that arrive without a page load.

// The copy button script from docs/block-anatomy.md, as documented.
if (navigator.clipboard && !window.hlCopyButtons) {
  window.hlCopyButtons = true;
  document.addEventListener("click", async (event) => {
    const button = event.target.closest(".hl-copy-button");
    if (!button) return;
    await navigator.clipboard.writeText(
      button.closest(".hl-block").querySelector(".hl-code").textContent,
    );
    button.dataset.copied = "";
    setTimeout(() => delete button.dataset.copied, 1500);
  });
  const show = () => {
    for (const button of document.querySelectorAll(".hl-copy-button[hidden]"))
      button.hidden = false;
  };
  show();
  new MutationObserver(show).observe(document.documentElement, {
    childList: true,
    subtree: true,
  });
}

// Token kinds: a click keeps a kind marked; pointing at a token names its classes.
for (const inspect of document.querySelectorAll(".inspect")) {
  const buttons = inspect.querySelectorAll("[data-kind]");
  for (const button of buttons) {
    button.addEventListener("click", () => {
      const on = button.getAttribute("aria-pressed") !== "true";
      for (const other of buttons) other.setAttribute("aria-pressed", "false");
      button.setAttribute("aria-pressed", String(on));
    });
  }
  const status = inspect.querySelector("[data-token-status]");
  const code = inspect.querySelector(".hl-code");
  if (!status || !code) continue;
  const idle = "Point at a token to see the classes the renderer gave it.";
  status.hidden = false;
  status.textContent = idle;
  code.addEventListener("mouseover", (event) => {
    const token = event.target.closest(".hl-code span[class]:not(.hl-line)");
    if (!token || !code.contains(token)) return;
    const line = token.closest(".hl-line");
    status.replaceChildren();
    const classes = document.createElement("b");
    classes.textContent = token.className;
    status.append(
      classes,
      `  ${JSON.stringify(token.textContent.slice(0, 40))}`,
      line ? `  line ${line.dataset.line}` : "",
    );
  });
  code.addEventListener("mouseleave", () => (status.textContent = idle));
}

// Forms that re-render on the server: the try-it form posts, the blocks workbench gets.
const send = async (output, request) => {
  output.setAttribute("aria-busy", "true");
  try {
    const response = await fetch(request.url, request);
    output.innerHTML = await request.read(response);
  } catch (error) {
    output.textContent = `The request failed: ${error.message}`;
  } finally {
    output.removeAttribute("aria-busy");
  }
};

const debounce = (fn, ms) => {
  let timer;
  return () => {
    clearTimeout(timer);
    timer = setTimeout(fn, ms);
  };
};

for (const form of document.querySelectorAll("form[data-try]")) {
  const output = document.getElementById("try-output");
  const run = () =>
    send(output, {
      url: form.action.split("#")[0],
      method: "POST",
      headers: { "X-Requested-With": "fetch" },
      body: new URLSearchParams(new FormData(form)),
      read: (response) => response.text(),
    });
  form.addEventListener("submit", (event) => {
    event.preventDefault();
    run();
  });
  form.addEventListener("change", run);
  form.querySelector("textarea")?.addEventListener("input", debounce(run, 350));
}

for (const form of document.querySelectorAll("form[data-workbench]")) {
  const output = document.querySelector("[data-workbench-output]");
  const run = () => {
    const query = new URLSearchParams(new FormData(form)).toString();
    const url = `${form.action.split("#")[0]}?${query}`;
    history.replaceState(null, "", `${url}#workbench`);
    send(output, {
      url,
      read: async (response) => {
        const page = new DOMParser().parseFromString(await response.text(), "text/html");
        return page.querySelector("[data-workbench-output]")?.innerHTML ?? "";
      },
    });
  };
  form.addEventListener("submit", (event) => {
    event.preventDefault();
    run();
  });
  form.addEventListener("change", run);
  for (const input of form.querySelectorAll('input[type="text"]'))
    input.addEventListener("input", debounce(run, 400));
}
