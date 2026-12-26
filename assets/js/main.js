/**
 * BookNest Minimal Client-Side Interactions
 */

document.addEventListener('DOMContentLoaded', function () {
  // 0. Dark / Light mode toggle
  const themeToggleBtn = document.getElementById('bnThemeToggle');
  const themeIcon = document.getElementById('bnThemeIcon');

  function applyThemeUI(theme) {
    document.documentElement.setAttribute('data-bn-theme', theme);
    document.documentElement.setAttribute('data-bs-theme', theme);
    if (themeIcon) {
      themeIcon.className = theme === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars';
    }
    if (themeToggleBtn) {
      themeToggleBtn.title = theme === 'dark' ? 'Switch to Light Mode' : 'Switch to Dark Mode';
    }
  }

  try {
    const savedTheme = localStorage.getItem('bn_theme') === 'dark' ? 'dark' : 'light';
    applyThemeUI(savedTheme);
  } catch (e) {
    applyThemeUI('light');
  }

  if (themeToggleBtn) {
    themeToggleBtn.addEventListener('click', function () {
      const current = document.documentElement.getAttribute('data-bn-theme') === 'dark' ? 'dark' : 'light';
      const next = current === 'dark' ? 'light' : 'dark';
      try {
        localStorage.setItem('bn_theme', next);
      } catch (e) {}
      applyThemeUI(next);
    });
  }

  // 1. Format selector on Book Details page
  const formatRadios = document.querySelectorAll('input[name="format_type"]');
  if (formatRadios.length > 0) {
    const qtyGroup = document.getElementById('physicalQtyGroup');
    const qtyInput = document.getElementById('bookQuantityInput');
    const selectedPriceEl = document.getElementById('selectedFormatPrice');
    const stockNoticeEl = document.getElementById('selectedFormatStock');
    const addToCartBtn = document.getElementById('addToCartBtn');

    function updateFormatState() {
      const checked = document.querySelector('input[name="format_type"]:checked');
      document.querySelectorAll('.bn-format-option').forEach(function (box) {
        box.classList.remove('selected');
      });

      if (!checked) return;

      const parentBox = checked.closest('.bn-format-option');
      if (parentBox) parentBox.classList.add('selected');

      const format = checked.value;
      const price = checked.getAttribute('data-price') || '';
      const stock = parseInt(checked.getAttribute('data-stock') || '0', 10);

      if (selectedPriceEl && price !== '') {
        selectedPriceEl.textContent = price;
      }

      if (format === 'physical') {
        if (qtyGroup) qtyGroup.classList.remove('d-none');
        if (qtyInput) {
          qtyInput.disabled = stock <= 0;
          qtyInput.max = stock > 0 ? String(stock) : '1';
          if (parseInt(qtyInput.value, 10) > stock && stock > 0) {
            qtyInput.value = String(stock);
          }
        }
        if (stockNoticeEl) {
          stockNoticeEl.textContent = stock > 0
            ? 'In stock: ' + stock + ' copies available for delivery.'
            : 'Currently out of stock for physical delivery.';
          stockNoticeEl.className = stock > 0 ? 'small text-success mt-2' : 'small text-danger mt-2';
        }
        if (addToCartBtn) {
          addToCartBtn.disabled = stock <= 0;
        }
      } else {
        if (qtyGroup) qtyGroup.classList.add('d-none');
        if (qtyInput) {
          qtyInput.value = '1';
        }
        if (stockNoticeEl) {
          stockNoticeEl.textContent = 'Instant PDF download available right after checkout.';
          stockNoticeEl.className = 'small text-muted mt-2';
        }
        if (addToCartBtn) {
          addToCartBtn.disabled = false;
        }
      }
    }

    formatRadios.forEach(function (radio) {
      radio.addEventListener('change', updateFormatState);
    });
    updateFormatState();
  }

  // 2. Author Submit / Edit Book format toggle (eBook / Physical / Both)
  const publishFormatSelect = document.getElementById('publishFormatMode');
  if (publishFormatSelect) {
    const ebookFields = document.getElementById('ebookFieldsSection');
    const physicalFields = document.getElementById('physicalFieldsSection');
    const ebookPriceInput = document.getElementById('ebookPriceInput');
    const physicalPriceInput = document.getElementById('physicalPriceInput');
    const physicalStockInput = document.getElementById('physicalStockInput');

    function togglePublishSections() {
      const mode = publishFormatSelect.value;
      const needEbook = (mode === 'ebook' || mode === 'both');
      const needPhysical = (mode === 'physical' || mode === 'both');

      if (ebookFields) ebookFields.classList.toggle('d-none', !needEbook);
      if (physicalFields) physicalFields.classList.toggle('d-none', !needPhysical);

      if (ebookPriceInput) ebookPriceInput.required = needEbook;
      if (physicalPriceInput) physicalPriceInput.required = needPhysical;
      if (physicalStockInput) physicalStockInput.required = needPhysical;
    }

    publishFormatSelect.addEventListener('change', togglePublishSections);
    togglePublishSections();
  }

  // 3. Checkout payment method reference format hint & COD toggle
  const paymentMethodSelect = document.getElementById('paymentMethodSelect');
  const utrNumberInput = document.getElementById('utrNumberInput');
  const paymentScreenshotInput = document.getElementById('paymentScreenshotInput');
  const utrFormatHint = document.getElementById('utrFormatHint');
  const onlineFields = document.getElementById('onlinePaymentProofFields');
  const codNoticeBox = document.getElementById('codNoticeBox');

  if (paymentMethodSelect && utrNumberInput && utrFormatHint) {
    const methodMeta = {
      upi: {
        placeholder: 'e.g., 412345678901',
        hint: 'Enter the 12-digit UPI UTR / RRN. Duplicate UTRs are blocked across all orders and authors.'
      },
      imps: {
        placeholder: 'e.g., 412345678901 or IMPS4123998811',
        hint: 'Enter your 12-digit IMPS RRN or 10-20 character alphanumeric IMPS reference. Duplicate UTRs are blocked.'
      },
      neft_rtgs: {
        placeholder: 'e.g., HDFCR5202612081234',
        hint: 'Enter NEFT/RTGS UTR starting with 4-letter bank code (12-22 alphanumeric chars). Duplicate UTRs are blocked.'
      },
      netbanking: {
        placeholder: 'e.g., NB20261208884120 or HDFC-NB-991024',
        hint: 'Enter your 8-30 character NetBanking bank transaction / reference ID. Duplicate references are blocked.'
      }
    };

    function updatePaymentMethodUI() {
      const val = paymentMethodSelect.value;
      const isCod = (val === 'cod');

      if (onlineFields) onlineFields.classList.toggle('d-none', isCod);
      if (codNoticeBox) codNoticeBox.classList.toggle('d-none', !isCod);

      utrNumberInput.required = !isCod;
      if (paymentScreenshotInput) paymentScreenshotInput.required = !isCod;

      if (!isCod) {
        const cfg = methodMeta[val] || methodMeta.upi;
        utrNumberInput.placeholder = cfg.placeholder;
        utrFormatHint.textContent = cfg.hint;
      }
    }

    paymentMethodSelect.addEventListener('change', updatePaymentMethodUI);
    updatePaymentMethodUI();
  }

  // 4. Author Subscription Plan selector (updates QR box label & price)
  const subPlanRadios = document.querySelectorAll('.sub-plan-radio');
  if (subPlanRadios.length > 0) {
    const planLabel = document.getElementById('selectedPlanLabel');
    const priceLabel = document.getElementById('selectedPlanPriceLabel');

    function updateSubPlanUI() {
      const checked = document.querySelector('.sub-plan-radio:checked');
      document.querySelectorAll('.sub-plan-radio').forEach(function (r) {
        const box = r.closest('.bn-format-option');
        if (box) box.classList.toggle('selected', r.checked);
      });
      if (checked) {
        if (planLabel) planLabel.textContent = checked.getAttribute('data-plan-name') || '';
        if (priceLabel) priceLabel.textContent = checked.getAttribute('data-plan-price') || '';
      }
    }

    subPlanRadios.forEach(function (radio) {
      radio.addEventListener('change', updateSubPlanUI);
    });
    updateSubPlanUI();
  }
});
