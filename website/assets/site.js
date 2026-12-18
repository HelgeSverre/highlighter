// Everything on the site works without this file. It adds: the copy buttons, the token
// marks on the home page, and form results that arrive without a page load.

// The copy button script from docs/block-anatomy.md, as documented.
if (navigator.clipboard && !window.hlCopyButtons) {
  window.hlCopyButtons = true;
  document.addEventListener("click", async (event) => {
    const button = event.target.closest(".hl-copy-button, .pg-copy-button");
    if (!button) return;
    const code = button.closest(".hl-block, .pg-block")?.querySelector(".hl-code, .pg-code");
    if (!code) return;
    await navigator.clipboard.writeText(code.textContent);
    button.dataset.copied = "";
    setTimeout(() => delete button.dataset.copied, 1500);
  });
  const show = () => {
    for (const button of document.querySelectorAll(".hl-copy-button[hidden], .pg-copy-button[hidden]"))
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

// Forms that re-render on the server: the playground posts, the blocks workbench gets.
// Only the answer to the latest request is shown, so a slow one cannot overwrite it.
let latest = 0;
const send = async (output, request) => {
  const id = ++latest;
  output.setAttribute("aria-busy", "true");
  try {
    const response = await fetch(request.url, request);
    const html = await request.read(response);
    if (id === latest) output.innerHTML = html;
  } catch (error) {
    if (id === latest) output.textContent = `The request failed: ${error.message}`;
  } finally {
    if (id === latest) output.removeAttribute("aria-busy");
  }
};

const debounce = (fn, ms) => {
  let timer;
  return () => {
    clearTimeout(timer);
    timer = setTimeout(fn, ms);
  };
};

// ANSI output: a real terminal emulator (xterm.js, loaded by the playground page) shows
// the exact bytes; the server-rendered copy inside stays when the script is missing.
const mountTerminals = (root) => {
  if (typeof Terminal === "undefined") return;
  for (const host of root.querySelectorAll(".pg-terminal[data-ansi]")) {
    const bytes = Uint8Array.from(atob(host.dataset.ansi), (c) => c.charCodeAt(0));
    const text = new TextDecoder().decode(bytes);
    const lines = text.replace(/\x1b\[[0-9;]*m/g, "").split("\n");
    const style = getComputedStyle(host);
    const terminal = new Terminal({
      rows: Math.max(lines.length, 1),
      cols: Math.max(80, ...lines.map((line) => line.length + 1)),
      convertEol: true,
      disableStdin: true,
      cursorInactiveStyle: "none",
      scrollback: 0,
      fontFamily: style.fontFamily,
      fontSize: parseFloat(style.fontSize) || 13,
      theme: {
        background: host.dataset.background,
        foreground: host.dataset.foreground,
        cursor: host.dataset.background,
      },
    });
    host.removeAttribute("data-ansi");
    host.replaceChildren();
    host.style.background = host.dataset.background;
    terminal.open(host);
    terminal.write(`\x1b[?25l${text}`);
  }
};

for (const form of document.querySelectorAll("form[data-playground]")) {
  const output = document.getElementById("pg-output");
  const textarea = form.querySelector("textarea");
  const tabs = document.querySelector("[data-tabs]");
  let active = "rendered";

  // Tabs: one pane at a time, the choice kept across re-renders.
  const showPane = () => {
    for (const pane of output.querySelectorAll("[data-pane]")) pane.hidden = pane.dataset.pane !== active;
    for (const tab of tabs.querySelectorAll("[data-tab]")) {
      const selected = tab.dataset.tab === active;
      tab.setAttribute("aria-selected", String(selected));
      tab.tabIndex = selected ? 0 : -1;
    }
  };
  tabs.hidden = false;
  output.classList.add("tabbed");
  tabs.addEventListener("click", (event) => {
    const tab = event.target.closest("[data-tab]");
    if (!tab) return;
    active = tab.dataset.tab;
    showPane();
  });
  tabs.addEventListener("keydown", (event) => {
    const all = [...tabs.querySelectorAll("[data-tab]")];
    const at = all.findIndex((tab) => tab.dataset.tab === active);
    const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
    if (!step) return;
    const next = all[(at + step + all.length) % all.length];
    active = next.dataset.tab;
    showPane();
    next.focus();
  });

  // The code is the sample until someone edits it; a sample follows the language, edited code stays.
  let pristine = "sample" in form.dataset;
  const run = (load = false) => {
    const body = new URLSearchParams(new FormData(form));
    if (load) {
      body.set("load", "1");
      pristine = true;
    }
    send(output, {
      url: form.action,
      method: "POST",
      headers: { "X-Requested-With": "fetch" },
      body,
      read: async (response) => {
        const data = await response.json();
        if (typeof data.code === "string") textarea.value = data.code;
        return data.output;
      },
    }).then(() => {
      showPane();
      mountTerminals(output);
    });
  };

  form.addEventListener("submit", (event) => {
    event.preventDefault();
    run(event.submitter?.name === "load");
  });
  form.addEventListener("change", (event) => {
    if (event.target === textarea) return;
    run(event.target.name === "lang" && (pristine || textarea.value.trim() === ""));
  });
  textarea.addEventListener("input", () => {
    pristine = false;
  });
  textarea.addEventListener("input", debounce(() => run(), 350));
  showPane();
  mountTerminals(output);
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
