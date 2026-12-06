"use strict";

window.RylvaFormGuidance = (() =>
{
  const fieldSelector = 'input[type="tel"], input[data-password-minimum]';
  const commonPasswords = new Set(["password", "password123", "12345678", "123456789", "qwerty123", "admin123"]);

  function nationalPhone(value)
  {
    const number = String(value ?? "").replace(/[\s().-]/g, "");
    if (number.startsWith("+62"))
    {
      return number.slice(3);
    }
    if (/^62[1-9]\d{6,12}$/.test(number))
    {
      return number.slice(2);
    }
    return number.startsWith("0") ? number.slice(1) : number;
  }

  function normalizePhone(value)
  {
    const national = nationalPhone(value);
    return /^\d+$/.test(national) ? "+62" + national : national;
  }

  function describe(input, description)
  {
    const ids = (input.getAttribute("aria-describedby") || "").split(/\s+/).filter(Boolean);
    input.setAttribute("aria-describedby", [description.id, ...ids].join(" "));
  }

  function addPhonePrefix(input)
  {
    const wrapper = document.createElement("div");
    wrapper.className = "form-phone-control";
    const prefix = document.createElement("span");
    prefix.className = "form-phone-prefix";
    prefix.id = input.id + "-country";
    prefix.textContent = "+62";
    input.value = nationalPhone(input.value);
    input.placeholder = "81234567890";
    input.inputMode = "tel";
    input.autocomplete = "tel-national";
    describe(input, prefix);
    input.before(wrapper);
    wrapper.append(prefix, input);
    const displayNationalNumber = () =>
    {
      input.value = nationalPhone(input.value);
    };
    input.addEventListener("change", displayNationalNumber);
  }

  function addPasswordGuidance(input)
  {
    const minimum = Number(input.dataset.passwordMinimum);
    const anchor = input.closest(".auth-field, .account-field, .report-field") || input.parentElement;
    anchor.classList.add("form-password-anchor");
    const checklist = document.createElement("ul");
    checklist.id = input.id + "-requirements";
    checklist.className = "form-password-requirements";
    checklist.hidden = true;
    describe(input, checklist);

    const requirements = [
      [`Minimal ${minimum} karakter`, (value) => Array.from(value).length >= minimum],
      ["Maksimal 128 karakter", (value) => Array.from(value).length <= 128],
      ["Hindari kata sandi umum seperti 12345678", (value) => !commonPasswords.has(value.toLowerCase())]
    ];
    const updates = requirements.map(([label, meetsRule]) =>
    {
      const item = document.createElement("li");
      const mark = document.createElement("span");
      mark.className = "form-password-mark";
      mark.setAttribute("aria-hidden", "true");
      mark.innerHTML = '<svg viewBox="0 0 16 16" width="12" height="12" focusable="false"><path d="m3 8 3 3 7-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
      const status = document.createElement("span");
      status.className = "form-guidance-sr";
      item.append(mark, status, document.createTextNode(label));
      checklist.append(item);
      return (value) =>
      {
        const met = Boolean(value) && meetsRule(value);
        item.dataset.met = String(met);
        status.textContent = met ? "Terpenuhi. " : "Belum terpenuhi. ";
      };
    });
    anchor.append(checklist);

    function refresh()
    {
      updates.forEach((update) => update(input.value));
    }

    function showChecklist()
    {
      refresh();
      checklist.hidden = false;
      checklist.dataset.placement = anchor.getBoundingClientRect().top < checklist.offsetHeight + 12 ? "below" : "above";
    }

    input.addEventListener("focus", showChecklist);
    input.addEventListener("input", refresh);
    anchor.addEventListener("focusout", (event) =>
    {
      if (!anchor.contains(event.relatedTarget))
      {
        checklist.hidden = true;
      }
    });
    anchor.addEventListener("keydown", (event) =>
    {
      if (event.key === "Escape" && !checklist.hidden)
      {
        event.preventDefault();
        checklist.hidden = true;
      }
    });
    if (input.matches(":focus"))
    {
      showChecklist();
    }
    else
    {
      refresh();
    }
  }

  function enhance(input)
  {
    if (input.dataset.formGuidance)
    {
      return;
    }
    input.dataset.formGuidance = "true";
    if (input.type === "tel")
    {
      addPhonePrefix(input);
    }
    else
    {
      addPasswordGuidance(input);
    }
  }

  document.addEventListener("formdata", (event) =>
  {
    for (const input of event.target.querySelectorAll('input[type="tel"][name]'))
    {
      if (event.formData.has(input.name))
      {
        event.formData.set(input.name, normalizePhone(input.value));
      }
    }
  }, true);

  document.querySelectorAll(fieldSelector).forEach(enhance);
  new MutationObserver((records) =>
  {
    for (const record of records)
    {
      for (const node of record.addedNodes)
      {
        if (node.nodeType === Node.ELEMENT_NODE)
        {
          if (node.matches(fieldSelector))
          {
            enhance(node);
          }
          node.querySelectorAll(fieldSelector).forEach(enhance);
        }
      }
    }
  }).observe(document.body, { childList: true, subtree: true });

  return { normalizePhone };
})();
