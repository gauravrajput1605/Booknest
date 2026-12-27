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

  // 3. Checkout payment method reference format hint, Demo Mode & COD toggle
  const paymentMethodSelect = document.getElementById('paymentMethodSelect');
  const utrNumberInput = document.getElementById('utrNumberInput');
  const paymentScreenshotInput = document.getElementById('paymentScreenshotInput');
  const utrFormatHint = document.getElementById('utrFormatHint');
  const onlineFields = document.getElementById('onlinePaymentProofFields');
  const codNoticeBox = document.getElementById('codNoticeBox');
  const demoNoticeBox = document.getElementById('demoPaymentNoticeBox');
  const cfSandboxNoticeBox = document.getElementById('cashfreeSandboxNoticeBox');
  const checkoutSubmitBtn = document.getElementById('checkoutSubmitBtn');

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
      const isDemo = (val === 'demo_upi');
      const isCashfree = (val === 'cashfree_sandbox');
      const needsProof = !isCod && !isDemo && !isCashfree;

      if (onlineFields) onlineFields.classList.toggle('d-none', !needsProof);
      if (codNoticeBox) codNoticeBox.classList.toggle('d-none', !isCod);
      if (demoNoticeBox) demoNoticeBox.classList.toggle('d-none', !isDemo);
      if (cfSandboxNoticeBox) cfSandboxNoticeBox.classList.toggle('d-none', !isCashfree);

      utrNumberInput.required = needsProof;
      if (paymentScreenshotInput) paymentScreenshotInput.required = needsProof;

      if (checkoutSubmitBtn) {
        if (isCashfree) {
          checkoutSubmitBtn.innerHTML = '<i class="bi bi-qr-code-scan me-2"></i>Pay with Cashfree Sandbox QR';
        } else if (isDemo) {
          checkoutSubmitBtn.innerHTML = '<i class="bi bi-qr-code me-2"></i>Proceed to Demo Payment Simulator';
        } else if (isCod) {
          checkoutSubmitBtn.innerHTML = '<i class="bi bi-cash-coin me-2"></i>Place Cash on Delivery Order';
        } else {
          checkoutSubmitBtn.innerHTML = '<i class="bi bi-upload me-2"></i>Submit Payment Proof &amp; Place Order';
        }
      }

      if (needsProof) {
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

  // 5. Sticky header compact search reveal on homepage scroll
  const homeNavSearch = document.getElementById('bnNavSearchForm');
  if (homeNavSearch && homeNavSearch.classList.contains('bn-nav-search-home')) {
    function toggleNavSearchOnScroll() {
      homeNavSearch.classList.toggle('is-visible', window.scrollY > 240);
    }
    window.addEventListener('scroll', toggleNavSearchOnScroll, { passive: true });
    toggleNavSearchOnScroll();
  }

  // 6. Hero Spotlight format toggle
  const spotFormatBtns = document.querySelectorAll('.bn-spot-format-btn');
  const spotFormatInput = document.getElementById('bnSpotFormatInput');
  const spotPriceText = document.getElementById('bnSpotPriceText');
  if (spotFormatBtns.length > 0) {
    spotFormatBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        spotFormatBtns.forEach(function (b) { b.classList.remove('active'); });
        btn.classList.add('active');
        if (spotFormatInput) spotFormatInput.value = btn.getAttribute('data-format') || 'ebook';
        if (spotPriceText) spotPriceText.textContent = btn.getAttribute('data-price') || '';
      });
    });
  }

  // 7. Homepage Category Tabs filtering
  const catTabBtns = document.querySelectorAll('#bnHomeCatTabs .bn-cat-tab');
  const catalogItems = document.querySelectorAll('#bnHomeCatalogGrid .bn-catalog-item');
  const catEmptyMsg = document.getElementById('bnHomeCatEmpty');
  if (catTabBtns.length > 0 && catalogItems.length > 0) {
    catTabBtns.forEach(function (tab) {
      tab.addEventListener('click', function () {
        catTabBtns.forEach(function (t) { t.classList.remove('active'); });
        tab.classList.add('active');
        const chosenCat = tab.getAttribute('data-cat') || 'all';
        let visibleCount = 0;
        catalogItems.forEach(function (item) {
          const itemCat = item.getAttribute('data-category-id');
          const show = (chosenCat === 'all' || chosenCat === itemCat);
          item.classList.toggle('d-none', !show);
          if (show) visibleCount++;
        });
        if (catEmptyMsg) catEmptyMsg.classList.toggle('d-none', visibleCount > 0);
      });
    });
  }

  // 8. Save / Bookmark Book buttons (persisted in localStorage)
  let savedBookIds = [];
  try {
    savedBookIds = JSON.parse(localStorage.getItem('bn_saved_books') || '[]');
    if (!Array.isArray(savedBookIds)) savedBookIds = [];
  } catch (e) {
    savedBookIds = [];
  }
  document.querySelectorAll('.bn-card-save-btn').forEach(function (btn) {
    const bid = btn.getAttribute('data-book-id');
    function syncBookmarkIcon() {
      const isSaved = savedBookIds.indexOf(bid) !== -1;
      btn.classList.toggle('saved', isSaved);
      const ic = btn.querySelector('i');
      if (ic) ic.className = isSaved ? 'bi bi-bookmark-fill' : 'bi bi-bookmark';
      btn.title = isSaved ? 'Saved in bookmarks' : 'Save book for later';
    }
    syncBookmarkIcon();
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      const idx = savedBookIds.indexOf(bid);
      if (idx === -1) savedBookIds.push(bid);
      else savedBookIds.splice(idx, 1);
      try {
        localStorage.setItem('bn_saved_books', JSON.stringify(savedBookIds));
      } catch (err) {}
      syncBookmarkIcon();
    });
  });

  // 9. Look Inside Sample Preview Modal
  const previewModalEl = document.getElementById('bnPreviewModal');
  if (previewModalEl) {
    document.querySelectorAll('.bn-look-inside-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        const title = btn.getAttribute('data-title') || '';
        const author = btn.getAttribute('data-author') || '';
        const category = btn.getAttribute('data-category') || 'Preview';
        const cover = btn.getAttribute('data-cover') || '';
        const desc = btn.getAttribute('data-desc') || '';
        const meta = btn.getAttribute('data-meta') || '';
        const priceNote = btn.getAttribute('data-price-note') || '';
        const detailsUrl = btn.getAttribute('data-url') || '#';

        const titleEl = document.getElementById('bnPreviewModalTitle');
        const catEl = document.getElementById('bnPreviewCategory');
        const coverEl = document.getElementById('bnPreviewCover');
        const metaEl = document.getElementById('bnPreviewMeta');
        const authorEl = document.getElementById('bnPreviewAuthor');
        const descEl = document.getElementById('bnPreviewDesc');
        const priceEl = document.getElementById('bnPreviewPriceNote');
        const linkEl = document.getElementById('bnPreviewDetailsLink');

        if (titleEl) titleEl.textContent = title;
        if (catEl) catEl.textContent = category;
        if (coverEl) { coverEl.src = cover; coverEl.alt = title; }
        if (metaEl) metaEl.textContent = meta;
        if (authorEl) authorEl.textContent = author;
        if (descEl) descEl.textContent = desc;
        if (priceEl) priceEl.textContent = priceNote;
        if (linkEl) linkEl.href = detailsUrl;
      });
    });
  }

  // 10. Author Payout Calculator (0% Commission vs 30% Platform Cut)
  const calcPrice = document.getElementById('bnCalcPrice');
  const calcCopies = document.getElementById('bnCalcCopies');
  const calcOther = document.getElementById('bnCalcOtherNet');
  const calcBn = document.getElementById('bnCalcBnNet');
  const calcSummary = document.getElementById('bnCalcSummary');
  if (calcPrice && calcCopies && calcOther && calcBn && calcSummary) {
    function formatInr(amount) {
      return (amount < 0 ? '-₹' : '₹') + Math.abs(amount).toLocaleString('en-IN');
    }
    function updatePayoutCalc() {
      const price = Math.max(0, parseFloat(calcPrice.value || '0'));
      const copies = Math.max(0, parseInt(calcCopies.value || '0', 10));
      const gross = price * copies;
      const otherNet = Math.round(gross * 0.70);
      const bnNet = Math.round(gross - 199);
      const extra = bnNet - otherNet;
      const breakEvenCopies = price > 0 ? Math.ceil(199 / (price * 0.30)) : 0;

      calcOther.textContent = formatInr(otherNet);
      calcBn.textContent = formatInr(bnNet);

      if (extra > 0) {
        calcSummary.innerHTML = 'You keep <strong>' + formatInr(extra) + '</strong> extra every month on BookNest.';
      } else if (breakEvenCopies > 0) {
        calcSummary.innerHTML = 'Break-even is just <strong>' + breakEvenCopies + ' copies/month</strong> &mdash; every sale after that keeps 30% more.';
      } else {
        calcSummary.textContent = 'Enter a book price to compare monthly payouts.';
      }
    }
    calcPrice.addEventListener('input', updatePayoutCalc);
    calcCopies.addEventListener('input', updatePayoutCalc);
    updatePayoutCalc();
  }
});
