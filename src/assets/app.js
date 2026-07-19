/* ==========================================================================
 * app.js — phpEvoDirLis progressive-enhancement layer (design §5)
 *
 * Vanilla, dependency-free, no third-party libraries, no external requests. A single
 * DOMContentLoaded IIFE that leaks no globals. CRUCIALLY: no server value is
 * ever interpolated into this file (CSP §6.3) — every dynamic string is read
 * from a data-* attribute at runtime. Every behaviour degrades gracefully with
 * JS disabled; this layer only enhances a page that already fully works.
 *
 * Behaviours: theme toggle, multi-file upload preview, drag-and-drop, upload
 * progress (XHR), debounced client filter, delete confirmation dialog, and the
 * new-folder dialog enhancement.
 * ======================================================================== */
(function () {
  "use strict";

  var THEME_KEY = "evdir-theme";
  var root = document.documentElement;

  /* ---- small helpers ------------------------------------------------------ */

  function qs(sel, ctx) {
    return (ctx || document).querySelector(sel);
  }
  function qsa(sel, ctx) {
    return Array.prototype.slice.call((ctx || document).querySelectorAll(sel));
  }
  function on(el, type, fn) {
    if (el) {
      el.addEventListener(type, fn);
    }
  }
  function debounce(fn, ms) {
    var timer = null;
    return function () {
      var ctx = this;
      var args = arguments;
      if (timer) {
        clearTimeout(timer);
      }
      timer = setTimeout(function () {
        fn.apply(ctx, args);
      }, ms);
    };
  }
  function dialogsSupported() {
    return typeof window.HTMLDialogElement !== "undefined";
  }
  function formatBytes(n) {
    if (!n) {
      return "0 B";
    }
    var units = ["B", "KB", "MB", "GB", "TB"];
    var i = Math.floor(Math.log(n) / Math.log(1024));
    if (i < 0) {
      i = 0;
    }
    if (i >= units.length) {
      i = units.length - 1;
    }
    return (n / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 1) + " " + units[i];
  }

  /* ---- theme toggle (design §2.3, §5) ------------------------------------- */

  function osPrefersDark() {
    return (
      typeof window.matchMedia === "function" &&
      window.matchMedia("(prefers-color-scheme: dark)").matches
    );
  }
  function currentTheme() {
    var t = root.getAttribute("data-theme");
    if (t === "light" || t === "dark") {
      return t;
    }
    return osPrefersDark() ? "dark" : "light";
  }
  function applyTheme(theme) {
    root.setAttribute("data-theme", theme);
    root.style.colorScheme = theme;
    try {
      localStorage.setItem(THEME_KEY, theme);
    } catch (e) {
      /* private mode / storage disabled — the page still themes for this view */
    }
  }
  function initThemeToggle() {
    var toggle = qs('[data-role="theme-toggle"]');
    if (!toggle) {
      return;
    }
    var reflect = function () {
      toggle.setAttribute(
        "aria-pressed",
        currentTheme() === "dark" ? "true" : "false"
      );
    };
    reflect();
    on(toggle, "click", function () {
      applyTheme(currentTheme() === "dark" ? "light" : "dark");
      reflect();
    });
  }

  /* ---- client-side filter (design §5) ------------------------------------- */

  function rowName(row) {
    var name = row.getAttribute("data-name");
    if (name !== null) {
      return name.toLowerCase();
    }
    var link = qs('[data-role="row-name"]', row);
    return (link ? link.textContent : "").toLowerCase();
  }
  function initFilter() {
    var input = qs('[data-role="filter"]');
    var listing = qs('[data-role="listing"]');
    if (!input || !listing) {
      return;
    }
    var status = qs('[data-role="filter-status"]');
    var apply = function () {
      var term = (input.value || "").trim().toLowerCase();
      var rows = qsa('[data-role="row"]', listing);
      var total = rows.length;
      var shown = 0;
      for (var i = 0; i < rows.length; i++) {
        var match = term === "" || rowName(rows[i]).indexOf(term) !== -1;
        rows[i].hidden = !match;
        if (match) {
          shown += 1;
        }
      }
      if (status) {
        if (term === "") {
          status.textContent = "";
        } else if (shown === 0) {
          status.textContent = 'No items match "' + input.value.trim() + '".';
        } else {
          status.textContent = shown + " of " + total + " items shown.";
        }
      }
    };
    on(input, "input", debounce(apply, 200));
    // Keep server-side filtering for JS-off, but don't reload when JS filters.
    var form = input.form;
    on(form, "submit", function (ev) {
      ev.preventDefault();
      apply();
    });
    var clear = qs('[data-role="clear-filter"]');
    on(clear, "click", function () {
      input.value = "";
      apply();
      input.focus();
    });
  }

  /* ---- multi-file preview + drag & drop (design §5) ----------------------- */

  function describeFiles(files) {
    if (!files || files.length === 0) {
      return "";
    }
    var total = 0;
    for (var i = 0; i < files.length; i++) {
      total += files[i].size || 0;
    }
    var label = files.length === 1 ? " file selected" : " files selected";
    return files.length + label + " (" + formatBytes(total) + ").";
  }
  function initUploadPreview() {
    var input = qs('[data-role="file-input"]');
    var preview = qs('[data-role="file-preview"]');
    if (!input) {
      return;
    }
    on(input, "change", function () {
      if (preview) {
        preview.textContent = describeFiles(input.files);
      }
    });
  }
  function initDropzone() {
    var zone = qs('[data-role="dropzone"]');
    var input = qs('[data-role="file-input"]');
    if (!zone || !input || typeof window.DataTransfer === "undefined") {
      return;
    }
    var reducedMotion =
      typeof window.matchMedia === "function" &&
      window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    on(zone, "dragover", function (ev) {
      ev.preventDefault();
      if (!reducedMotion) {
        zone.classList.add("is-dragover");
      }
    });
    on(zone, "dragleave", function () {
      zone.classList.remove("is-dragover");
    });
    on(zone, "drop", function (ev) {
      ev.preventDefault();
      zone.classList.remove("is-dragover");
      var dt = ev.dataTransfer;
      if (dt && dt.files && dt.files.length) {
        try {
          input.files = dt.files;
        } catch (e) {
          return; /* older engine — the native picker still works */
        }
        input.dispatchEvent(new Event("change", { bubbles: true }));
      }
    });
  }

  /* ---- upload progress via XHR (design §3.6, §5) -------------------------- */

  function initUploadProgress() {
    var form = qs('[data-role="upload-form"]');
    if (!form || typeof window.FormData === "undefined" || typeof window.XMLHttpRequest === "undefined") {
      return;
    }
    var wrap = qs('[data-role="progress-wrap"]', form);
    var bar = qs('[data-role="progress"]', form);
    var live = qs('[data-role="progress-status"]', form);

    var setPct = function (pct) {
      if (bar) {
        bar.value = pct;
        bar.setAttribute("aria-valuenow", String(pct));
      }
      if (wrap) {
        // CSP-safe: a custom property set by trusted script, NOT a style attr.
        wrap.style.setProperty("--ev-progress", String(pct));
      }
    };
    var announce = function (msg) {
      if (live) {
        live.textContent = msg;
      }
    };

    on(form, "submit", function (ev) {
      var input = qs('input[type="file"]', form);
      if (!input || !input.files || input.files.length === 0) {
        return; /* nothing chosen — let the native form behaviour proceed */
      }
      ev.preventDefault();
      var data = new FormData(form);
      var xhr = new XMLHttpRequest();
      xhr.open((form.getAttribute("method") || "post").toUpperCase(), form.getAttribute("action") || "", true);
      if (wrap) {
        wrap.hidden = false;
      }
      setPct(0);
      announce("Uploading " + input.files.length + " file(s)…");
      if (xhr.upload) {
        xhr.upload.addEventListener("progress", function (e) {
          if (e.lengthComputable) {
            setPct(Math.round((e.loaded / e.total) * 100));
          }
        });
      }
      xhr.addEventListener("load", function () {
        setPct(100);
        announce("Upload complete.");
        // Reflect the server's PRG result / refreshed listing.
        window.location.reload();
      });
      xhr.addEventListener("error", function () {
        announce("Upload failed. Please try again.");
      });
      xhr.send(data);
    });
  }

  /* ---- delete confirmation dialog (design §3.3, §5) ----------------------- */

  function initDeleteConfirm() {
    var dialog = qs('[data-role="confirm-dialog"]');
    if (!dialog || !dialogsSupported()) {
      return; /* no-JS / no-dialog: the form posts to a server confirm page */
    }
    var nameSlot = qs('[data-role="confirm-name"]', dialog);
    var cancel = qs('[data-role="confirm-cancel"]', dialog);
    var accept = qs('[data-role="confirm-accept"]', dialog);
    var pendingForm = null;
    var opener = null;

    qsa("form[data-confirm]").forEach(function (form) {
      on(form, "submit", function (ev) {
        ev.preventDefault();
        pendingForm = form;
        opener = document.activeElement;
        if (nameSlot) {
          nameSlot.textContent = form.getAttribute("data-confirm") || "";
        }
        dialog.showModal();
        if (cancel) {
          cancel.focus(); /* safer default than the destructive action */
        }
      });
    });

    on(cancel, "click", function () {
      dialog.close();
    });
    on(accept, "click", function () {
      var form = pendingForm;
      dialog.close();
      if (form) {
        form.submit(); /* native submit() bypasses the interceptor above */
      }
    });
    // Click on the backdrop cancels (mirrors Escape).
    on(dialog, "click", function (ev) {
      if (ev.target === dialog) {
        dialog.close();
      }
    });
    // Escape (cancel event) and Cancel both land here — restore focus.
    on(dialog, "close", function () {
      if (opener && typeof opener.focus === "function") {
        opener.focus();
      }
      pendingForm = null;
    });
  }

  /* ---- new-folder dialog enhancement (design §3.3, §5) -------------------- */

  function initNewFolder() {
    var open = qs('[data-role="new-folder-open"]');
    var dialog = qs('[data-role="new-folder-dialog"]');
    if (!open || !dialog || !dialogsSupported()) {
      return; /* the inline form remains the working baseline */
    }
    var inline = qs('[data-role="new-folder-inline"]');
    if (inline) {
      inline.hidden = true;
    }
    open.hidden = false;
    on(open, "click", function () {
      dialog.showModal();
      var field = qs('[data-role="new-folder-input"]', dialog);
      if (field) {
        field.focus();
      }
    });
    var cancel = qs('[data-role="new-folder-cancel"]', dialog);
    on(cancel, "click", function () {
      dialog.close();
    });
    on(dialog, "click", function (ev) {
      if (ev.target === dialog) {
        dialog.close();
      }
    });
  }

  /* ---- boot --------------------------------------------------------------- */

  function init() {
    initThemeToggle();
    initFilter();
    initUploadPreview();
    initDropzone();
    initUploadProgress();
    initDeleteConfirm();
    initNewFolder();
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
