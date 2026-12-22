/**
 * Syrian Home POS - Inventory & Price Manager Controller (شاشة جرد المخزون وتعديل الأسعار والتصنيفات)
 * Supports:
 * 1. Main Categories (التصنيفات الأساسية) and Sub Categories (التصنيفات الفرعية)
 * 2. Barcode Scanning / Automatic Barcode Generator
 * 3. Piece vs Weight Unit Types
 * 4. Real-time Inventory & Price Sync with Server
 */

const SUPERMARKET_TAXONOMY = {
  'أجبان وألبان': [
    'أجبان سورية وبلدية',
    'جبنة حلوم وموزاريلا',
    'أجبان صفراء ورومي وشيدر',
    'حليب ولبن ورايب',
    'زبدة وقشطة وكريمة'
  ],
  'مكسرات وتسالي وحلويات': [
    'مكسرات نيئة ومحمصة',
    'حلويات شرقية ومعمول',
    'حلاوة وطحينة',
    'شيكولاتة وبسكويت وسكاكر',
    'لب وفول سوداني ومقرمشات'
  ],
  'عطارة وتوابل وزيوت': [
    'بهارات وتوابل سورية',
    'زيت زيتون وزيوت نباتية',
    'أعشاب وزهورات ومشروبات ساخنة',
    'بقوليات وحبوب',
    'مخللات وزيتون وورق عنب'
  ],
  'مخبوزات ومعجنات': [
    'خبز سوري وتورتيلا',
    'مناقيش وفطائر وسمبوسك',
    'كعك وشابورة وبقسماط'
  ],
  'لحوم ودواجن ومصنعات': [
    'لانشون وبسطرمة وروستو',
    'سجق وسوسيس ومصنعات',
    'لحوم ودواجن مجمدة'
  ],
  'مشروبات وعصائر ومياه': [
    'مياه معدنية وفوارة',
    'عصائر طبيعية ومشروبات غازية',
    'شاي وقهوة وسريع التحضير'
  ],
  'معلبات ومواد غذائية': [
    'تونة وسردين وأسماك',
    'صلصة ومعجون طماطم',
    'مكرونة وأرز وشعرية',
    'سمن وزيوت طهي',
    'معلبات جاهزة وفول'
  ],
  'منظفات وعناية منزلية': [
    'مسحوق غسيل ومنعم أقمشة',
    'صابون سائل وسوائل تنظيف',
    'معطرات ومطهرات',
    'مناديل وورقيات'
  ],
  'عام': [
    'متنوع'
  ]
};

class InventoryController {
  constructor() {
    this.selectedProduct = null;
    this.originalStock = 0;
    this.pendingImageBase64 = null;
    this.searchDebounceTimer = null;
    this._auditSearchSeq = 0;
    this._refreshReqSeq = 0;
    this.isScanningToInputField = false;
    this.isScanningToPackField = false;
    this.initCategoryDatalists();
    this.bindInventoryUiEvents();
  }

  bindInventoryUiEvents() {
    const bind = () => {
      const searchEl = document.getElementById('inv-search-input');
      if (searchEl && !searchEl.dataset.liveBound) {
        searchEl.dataset.liveBound = '1';
        searchEl.addEventListener('input', () => {
          clearTimeout(this.searchDebounceTimer);
          const v = searchEl.value.trim();
          if (!v) {
            this.hideSearchResults();
            return;
          }
          if (v.length >= 2) {
            this.searchDebounceTimer = setTimeout(() => {
              this.searchProductForAudit(v, true);
            }, 320);
          }
        });
      }
      ['inv-prod-stock', 'inv-prod-cost', 'inv-prod-price'].forEach((id) => {
        const el = document.getElementById(id);
        if (el && !el.dataset.adjBound) {
          el.dataset.adjBound = '1';
          el.addEventListener('input', () => this.onStockInputChanged());
        }
      });
    };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', bind);
    } else {
      bind();
    }
  }

  isRealImageUrl(url) {
    const u = String(url || '').trim().toLowerCase();
    if (!u) return false;
    return !(
      u.includes('placeholder.php') ||
      u.includes('/placeholder') ||
      u === 'placeholder.png' ||
      u === 'placeholder.jpg' ||
      u.includes('no-image') ||
      u.includes('no_image')
    );
  }

  resolveImageFullUrl(rel) {
    const u = String(rel || '').trim();
    if (!this.isRealImageUrl(u)) return '';
    if (u.startsWith('http://') || u.startsWith('https://') || u.startsWith('data:') || u.startsWith('/')) {
      return u;
    }
    return '../' + u.replace(/^\.\//, '');
  }

  hideSearchResults() {
    const box = document.getElementById('inv-search-results');
    if (box) {
      box.innerHTML = '';
      box.classList.add('hidden');
    }
  }

  renderSearchResults(matches, query) {
    const box = document.getElementById('inv-search-results');
    if (!box) return;
    if (!matches || matches.length === 0) {
      box.innerHTML = `<div class="col-span-full p-4 rounded-2xl bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-xs font-bold text-amber-800 dark:text-amber-200 flex items-center justify-between gap-3"><span>لم يتم العثور على أصناف تطابق "${this.escapeHtmlStr(query)}"</span><button type="button" onclick="window.inventoryController.openNewProductForm()" class="px-3 py-1.5 rounded-xl bg-amber-600 text-white text-xs">+ إضافة كصنف جديد</button></div>`;
      box.classList.remove('hidden');
      return;
    }

    this._lastSearchMatches = matches;
    box.innerHTML = matches.map((p, idx) => {
      const imgUrl = this.resolveImageFullUrl(p.image_url || p.image || '');
      const hasImg = !!imgUrl;
      const thumbHtml = hasImg
        ? `<img src="${this.escapeHtmlStr(imgUrl)}" class="w-14 h-14 rounded-xl object-cover border border-emerald-200 shrink-0">`
        : `<div class="w-14 h-14 rounded-xl border border-dashed border-amber-300 bg-amber-50 text-amber-600 flex items-center justify-center text-[10px] font-bold shrink-0 text-center leading-tight px-1">بدون صورة</div>`;
      const badgeHtml = hasImg
        ? `<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">بالـمتجر ✅</span>`
        : `<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200">مخفي ⚠️</span>`;
      const bc = p.barcode || p.local_code || '—';
      const stockNum = parseFloat(p.stock || 0);
      return `
        <button type="button" onclick="window.inventoryController.selectSearchResult(${idx})" class="text-right p-3 rounded-2xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 hover:border-indigo-400 hover:shadow-md transition flex items-center gap-3 w-full">
          ${thumbHtml}
          <div class="flex-1 min-w-0">
            <div class="flex items-center justify-between gap-1.5 mb-1">
              ${badgeHtml}
              <span class="font-mono font-black text-xs text-indigo-600">${parseFloat(p.price || 0).toFixed(2)} ج.م</span>
            </div>
            <div class="font-bold text-xs text-gray-900 dark:text-white truncate">${this.escapeHtmlStr(p.name || '')}</div>
            <div class="text-[10px] font-mono text-gray-500 mt-0.5 truncate">باركود: ${this.escapeHtmlStr(bc)} | مخزون: ${stockNum}</div>
          </div>
        </button>
      `;
    }).join('');
    box.classList.remove('hidden');
  }

  upsertLocalProduct(prod) {
    if (!prod || !prod.id || !Array.isArray(window.app?.products)) return;
    const pid = Number(prod.id);
    const idx = window.app.products.findIndex(item => Number(item.id) === pid);
    if (idx > -1) {
      window.app.products[idx] = { ...window.app.products[idx], ...prod };
    } else {
      window.app.products.unshift(prod);
    }
  }

  async refreshSelectedProductFromServer(targetProduct) {
    const targetId = Number(targetProduct?.id || 0);
    if (!navigator.onLine || !targetId) return;
    const reqSeq = ++this._refreshReqSeq;
    try {
      const fresh = await window.api.lookupProductById(targetId);
      if (reqSeq !== this._refreshReqSeq) return;
      if (!fresh || !fresh.success || !fresh.product) return;
      if (Number(fresh.product.id) !== targetId) return;
      if (Number(this.selectedProduct?.id || 0) !== targetId) return;
      this.upsertLocalProduct(fresh.product);
      this.loadProductToForm(fresh.product);
    } catch (e) {}
  }

  async selectSearchResult(idx) {
    const p = (this._lastSearchMatches || [])[idx];
    if (!p) return;
    clearTimeout(this.searchDebounceTimer);
    this._auditSearchSeq++;
    this.hideSearchResults();
    this.loadProductToForm(p);
    await this.refreshSelectedProductFromServer(p);
  }

  escapeHtmlStr(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  renderProductPhotoState(imageUrl, gallery = []) {
    const cleanMain = this.resolveImageFullUrl(imageUrl);
    const prevEl = document.getElementById('inv-prod-image-preview');
    const emptyEl = document.getElementById('inv-prod-image-empty');
    const badgeEl = document.getElementById('inv-store-visibility-badge');
    const removeBtn = document.getElementById('inv-btn-remove-image');
    const galEl = document.getElementById('inv-prod-gallery-list');

    if (cleanMain) {
      if (prevEl) { prevEl.src = cleanMain; prevEl.classList.remove('hidden'); }
      if (emptyEl) emptyEl.classList.add('hidden');
      if (badgeEl) {
        badgeEl.textContent = '✅ ظاهر على المتجر الإلكتروني';
        badgeEl.className = 'px-3 py-1 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200';
      }
      if (removeBtn) removeBtn.classList.remove('hidden');
    } else {
      if (prevEl) { prevEl.src = ''; prevEl.classList.add('hidden'); }
      if (emptyEl) emptyEl.classList.remove('hidden');
      if (badgeEl) {
        badgeEl.textContent = '⚠️ مخفي عن المتجر (بدون صورة)';
        badgeEl.className = 'px-3 py-1 rounded-full text-[11px] font-bold bg-amber-50 text-amber-800 border border-amber-200';
      }
      if (removeBtn) removeBtn.classList.add('hidden');
    }

    if (galEl) {
      const realGal = Array.isArray(gallery) ? gallery.filter(g => this.isRealImageUrl(g.image_path)) : [];
      if (realGal.length > 0 && this.selectedProduct?.id) {
        galEl.innerHTML = realGal.map(g => `
          <div class="relative group w-12 h-12 rounded-lg overflow-hidden border border-gray-200">
            <img src="${this.escapeHtmlStr(this.resolveImageFullUrl(g.image_path))}" class="w-full h-full object-cover">
            <button type="button" onclick="window.inventoryController.deleteSingleGalleryImage(${Number(g.id)})" class="absolute inset-0 bg-black/55 text-white text-[10px] font-bold opacity-0 group-hover:opacity-100 transition flex items-center justify-center" title="حذف">✕</button>
          </div>
        `).join('');
      } else {
        galEl.innerHTML = '';
      }
    }
  }

  compressImageToBase64(file, maxDim = 1000, quality = 0.86) {
    return new Promise((resolve, reject) => {
      const reader = new FileReader();
      reader.onerror = () => reject(new Error('فشل قراءة ملف الصورة'));
      reader.onload = (ev) => {
        const dataUrl = ev.target.result;
        const img = new Image();
        img.onload = () => {
          let w = img.width;
          let h = img.height;
          if (w > maxDim || h > maxDim) {
            if (w >= h) { h = Math.round((h * maxDim) / w); w = maxDim; }
            else { w = Math.round((w * maxDim) / h); h = maxDim; }
          }
          const canvas = document.createElement('canvas');
          canvas.width = w;
          canvas.height = h;
          const ctx = canvas.getContext('2d');
          ctx.drawImage(img, 0, 0, w, h);
          resolve(canvas.toDataURL('image/jpeg', quality));
        };
        img.onerror = () => resolve(dataUrl);
        img.src = dataUrl;
      };
      reader.readAsDataURL(file);
    });
  }

  async handleImageFileSelected(inputEl) {
    const file = inputEl?.files?.[0];
    if (!file) return;
    try {
      const b64 = await this.compressImageToBase64(file);
      if (!this.selectedProduct || !this.selectedProduct.id || this.selectedProduct.isNew) {
        this.pendingImageBase64 = b64;
        this.renderProductPhotoState(b64, []);
        window.app?.showToast('📷 تم تجهيز الصورة — اضغط حفظ الصنف لإتمام النشر بالمتجر', 'info');
        inputEl.value = '';
        return;
      }

      window.app?.showLoading(true, 'جاري رفع الصورة ونشر المنتج بالمتجر...');
      const res = await window.api.uploadProductImage({
        product_id: this.selectedProduct.id,
        image_base64: b64,
        set_main: true,
      });
      window.app?.showLoading(false);
      inputEl.value = '';

      if (res && res.success) {
        this.selectedProduct.image_url = res.image_url;
        this.selectedProduct.has_real_image = true;
        this.selectedProduct.gallery = res.gallery || [];
        this.renderProductPhotoState(res.image_url, res.gallery || []);
        this.applyMainImageToFirstVariantIfEmpty(res.image_url);

        if (Array.isArray(window.app?.products)) {
          const idx = window.app.products.findIndex(pr => pr.id === this.selectedProduct.id);
          if (idx > -1) {
            window.app.products[idx].image_url = res.image_url;
            window.app.products[idx].has_real_image = true;
            localStorage.setItem('syrian_home_products', JSON.stringify(window.app.products));
            window.app?.renderProducts();
          }
        }
        window.posScanner?.playSuccessBeep?.();
        window.app?.showToast('✅ تم رفع الصورة ونُشر المنتج الآن على المتجر الإلكتروني!', 'success');
      } else {
        window.app?.showToast(res?.error || 'تعذر رفع الصورة', 'error');
      }
    } catch (err) {
      window.app?.showLoading(false);
      window.app?.showToast('خطأ في رفع الصورة: ' + err.message, 'error');
    }
  }

  async removeSelectedProductImage() {
    if (!this.selectedProduct?.id) {
      this.pendingImageBase64 = null;
      this.renderProductPhotoState('', []);
      return;
    }
    if (!confirm('هل تريد حذف صور هذا المنتج وإخفاؤه من واجهة المتجر الإلكتروني؟ (سيبقى متاحاً في الكاشير)')) return;
    await this.deleteSingleGalleryImage(0);
  }

  async deleteSingleGalleryImage(imageId = 0) {
    if (!this.selectedProduct?.id) return;
    try {
      window.app?.showLoading(true, 'جاري تحديث صور المنتج...');
      const res = await window.api.deleteProductImage(this.selectedProduct.id, imageId);
      window.app?.showLoading(false);
      if (res && res.success) {
        this.selectedProduct.image_url = res.image_url || '';
        this.selectedProduct.has_real_image = !!res.has_real_image;
        this.selectedProduct.gallery = res.gallery || [];
        this.renderProductPhotoState(this.selectedProduct.image_url, this.selectedProduct.gallery);
        if (Array.isArray(window.app?.products)) {
          const idx = window.app.products.findIndex(pr => pr.id === this.selectedProduct.id);
          if (idx > -1) {
            window.app.products[idx].image_url = this.selectedProduct.image_url;
            window.app.products[idx].has_real_image = this.selectedProduct.has_real_image;
            localStorage.setItem('syrian_home_products', JSON.stringify(window.app.products));
            window.app?.renderProducts();
          }
        }
        window.app?.showToast(res.message || 'تم تحديث الصورة بنجاح', 'info');
      } else {
        window.app?.showToast(res?.error || 'تعذر حذف الصورة', 'error');
      }
    } catch (e) {
      window.app?.showLoading(false);
      window.app?.showToast('تعذر الاتصال بالخادم أثناء حذف الصورة', 'error');
    }
  }

  onStockInputChanged() {
    const card = document.getElementById('inv-adjustment-card');
    if (!card) return;

    if (!this.selectedProduct || this.selectedProduct.isNew || !this.selectedProduct.id) {
      card.classList.add('hidden');
      return;
    }

    const oldQty = parseFloat(this.originalStock || 0) || 0;
    const newQty = parseFloat(document.getElementById('inv-prod-stock')?.value || 0) || 0;
    const diff = Math.round((newQty - oldQty) * 1000) / 1000;

    if (Math.abs(diff) < 0.0005) {
      card.classList.add('hidden');
      return;
    }

    card.classList.remove('hidden');
    const diffBadge = document.getElementById('inv-adj-diff-badge');
    if (diffBadge) {
      diffBadge.textContent = `من ${oldQty} إلى ${newQty} (${diff > 0 ? '+' : ''}${diff})`;
    }

    const sel = document.getElementById('inv-adj-reason');
    if (sel) {
      const options = diff < 0
        ? [
            { v: 'shortage_loss', t: 'نقص: عجز / تالف جرد (خسائر غير نقدية — الصندوق محفوظ)' },
            { v: 'unrecorded_sale', t: 'نقص: مبيعات نقدية غير مسجلة (+ دخول كاش بالصندوق)' },
            { v: 'shortage_cash_expense', t: 'نقص: خصم عجز نقدي من الصندوق (- صرف كاش)' },
            { v: 'count_only', t: 'تصحيح رصيد دفتري / افتتاحي (تعديل كمية فقط)' },
          ]
        : [
            { v: 'surplus_gain', t: 'زيادة: فائض جرد طبيعي (زيادة مخزون — الصندوق محفوظ)' },
            { v: 'surplus_cash_purchase', t: 'زيادة: مشتريات مدفوعة كاش من الصندوق (- صرف كاش)' },
            { v: 'count_only', t: 'تصحيح رصيد دفتري / افتتاحي (تعديل كمية فقط)' },
          ];

      const validCodes = options.map(o => o.v);
      const prevVal = sel.value;
      sel.innerHTML = options.map(o => `<option value="${o.v}">${o.t}</option>`).join('');
      sel.value = validCodes.includes(prevVal) ? prevVal : options[0].v;
    }

    const reasonCode = sel?.value || (diff < 0 ? 'shortage_loss' : 'surplus_gain');
    const cost = parseFloat(document.getElementById('inv-prod-cost')?.value || 0) || 0;
    const price = parseFloat(document.getElementById('inv-prod-price')?.value || 0) || 0;
    const absQty = Math.abs(diff);
    const customCashRaw = document.getElementById('inv-adj-cash-amount')?.value;
    const customCash = customCashRaw !== '' && customCashRaw !== undefined ? parseFloat(customCashRaw) : NaN;
    const cashInp = document.getElementById('inv-adj-cash-amount');

    let cashImpactText = '0.00 ج.م (الصندوق يظل مطابقاً للدرج ولا يحدث عجز/زيادة كاش)';
    let cashBadgeClass = 'text-emerald-700 font-bold';
    let allowCashInput = false;

    if (reasonCode === 'unrecorded_sale') {
      allowCashInput = true;
      const amt = !isNaN(customCash) && customCash > 0 ? customCash : absQty * price;
      cashImpactText = `+${amt.toFixed(2)} ج.م (يدخل الصندوق كمبيعات كاش وتُنشأ فاتورة دريم سوفت)`;
      cashBadgeClass = 'text-blue-700 font-extrabold';
    } else if (reasonCode === 'shortage_cash_expense') {
      allowCashInput = true;
      const amt = !isNaN(customCash) && customCash > 0 ? customCash : absQty * (cost > 0 ? cost : price);
      cashImpactText = `-${amt.toFixed(2)} ج.م (يُخصم كمصروف عجز نقدي من الصندوق)`;
      cashBadgeClass = 'text-rose-700 font-extrabold';
    } else if (reasonCode === 'surplus_cash_purchase') {
      allowCashInput = true;
      const amt = !isNaN(customCash) && customCash > 0 ? customCash : absQty * (cost > 0 ? cost : price);
      cashImpactText = `-${amt.toFixed(2)} ج.م (يُخصم من الصندوق كمشتريات بضاعة كاش)`;
      cashBadgeClass = 'text-rose-700 font-extrabold';
    } else if (reasonCode === 'shortage_loss') {
      const lossAmt = absQty * cost;
      cashImpactText = `0.00 ج.م للصندوق | خسائر تالف/عجز: ${lossAmt.toFixed(2)} ج.م (بالتكلفة)`;
      cashBadgeClass = 'text-amber-800 font-bold';
    }

    if (cashInp) {
      cashInp.disabled = !allowCashInput;
      if (!allowCashInput) cashInp.classList.add('opacity-50');
      else cashInp.classList.remove('opacity-50');
    }

    const prevBox = document.getElementById('inv-stock-impact-preview');
    if (prevBox) {
      prevBox.innerHTML = `
        <span class="font-bold text-gray-600 dark:text-gray-300">قيمة الفرق بالتكلفة: <b class="font-mono">${(absQty * cost).toFixed(2)} ج.م</b></span>
        <span class="${cashBadgeClass}">تأثير الصندوق: ${cashImpactText}</span>
      `;
    }
    this.isScanningToInputField = false;
    this.isScanningToPackField = false;
    this.initCategoryDatalists();
  }

  initCategoryDatalists() {
    if (window.categoryController) {
      window.categoryController.updateDatalists();
      return;
    }
    // Fallback if categoryController not yet ready
    const mainList = document.getElementById('list-main-categories');
    if (mainList) {
      const allMains = Object.keys(SUPERMARKET_TAXONOMY);
      mainList.innerHTML = allMains.map(cat => `<option value="${cat}"></option>`).join('');
    }
  }

  onMainCategoryChanged() {
    if (window.categoryController) {
      window.categoryController.refreshSubCategoryDatalist();
      return;
    }
    const mainCat = document.getElementById('inv-prod-category')?.value.trim() || '';
    const subList = document.getElementById('list-sub-categories');
    if (!subList) return;

    const subSuggestions = SUPERMARKET_TAXONOMY[mainCat] || [];
    subList.innerHTML = subSuggestions.map(sub => `<option value="${sub}"></option>`).join('');
  }

  openCategoryManagerModal(preselectedMain = '', forSub = false) {
    if (window.categoryController) {
      window.categoryController.openCategoryManagerModal(preselectedMain, forSub);
    }
  }

  async searchProductForAudit(query, isLiveTyping = false) {
    if (!isLiveTyping) {
      clearTimeout(this.searchDebounceTimer);
    }
    const q = (query || document.getElementById('inv-search-input')?.value || '').trim();
    if (!q) {
      this.hideSearchResults();
      window.app?.showToast('يرجى إدخال اسم المنتج أو الباركود', 'error');
      return;
    }

    const searchSeq = ++this._auditSearchSeq;

    const parsed = window.BarcodeParser ? window.BarcodeParser.parse(q) : {
      isScale: /^20\d{11}$/.test(q),
      itemCode: /^20\d{11}$/.test(q) ? q.slice(2, 7) : q,
      originalBarcode: q
    };

    const qLower = q.toLowerCase();
    const localList = Array.isArray(window.app?.products) ? window.app.products : [];

    // 1. Check prioritized exact barcode / scale / local_code / pack_barcode match first (auto-open!)
    // Avoid auto-opening on very short partial typing (e.g. 2-5 digits while user is still typing).
    const allowAutoOpen = !isLiveTyping || parsed.isScale || q.length >= 6;
    const exactMatch = allowAutoOpen ? (
      window.BarcodeParser
        ? window.BarcodeParser.findBestMatch(parsed, localList)
        : localList.find(p =>
            (p.barcode && String(p.barcode).trim() === q) ||
            (p.barcode2 && String(p.barcode2).trim() === q) ||
            (p.barcode3 && String(p.barcode3).trim() === q) ||
            (p.pack_barcode && String(p.pack_barcode).trim() === q) ||
            (p.local_code && String(p.local_code).trim().toLowerCase() === qLower)
          )
    ) : null;

    if (exactMatch) {
      this.hideSearchResults();
      this.loadProductToForm(exactMatch);
      this.refreshSelectedProductFromServer(exactMatch);
      return;
    }

    // 2. Gather multi-match candidates by name / partial barcode / local_code
    let matches = localList.filter(p => {
      const n = String(p.name || '').toLowerCase();
      const b = String(p.barcode || '').toLowerCase();
      const b2 = String(p.barcode2 || '').toLowerCase();
      const b3 = String(p.barcode3 || '').toLowerCase();
      const bp = String(p.pack_barcode || '').toLowerCase();
      const lc = String(p.local_code || '').toLowerCase();
      const allB = String(p.all_barcodes || '').toLowerCase();
      return n.includes(qLower) || b.includes(qLower) || b2.includes(qLower) || b3.includes(qLower) || bp.includes(qLower) || lc.includes(qLower) || allB.includes(qLower);
    }).slice(0, 24);

    if (navigator.onLine && matches.length < 5) {
      try {
        if (!isLiveTyping) window.app?.showLoading(true, 'جاري البحث عن الصنف...');
        const searchRes = await window.api.searchProducts(q, 24);
        window.app?.showLoading(false);
        if (searchSeq !== this._auditSearchSeq) return;
        if (searchRes && searchRes.success && Array.isArray(searchRes.products) && searchRes.products.length > 0) {
          const seenIds = new Set(matches.map(m => Number(m.id)));
          searchRes.products.forEach(sp => {
            if (!seenIds.has(Number(sp.id))) {
              matches.push(sp);
              seenIds.add(Number(sp.id));
            }
          });
        }
      } catch (err) {
        window.app?.showLoading(false);
      }
    }

    if (searchSeq !== this._auditSearchSeq) return;

    if (matches.length === 1 && !isLiveTyping) {
      this.hideSearchResults();
      this.loadProductToForm(matches[0]);
      this.refreshSelectedProductFromServer(matches[0]);
      return;
    }
    if (matches.length > 0) {
      this.renderSearchResults(matches, q);
      return;
    }

    // 3. Fallback direct barcode API check (for newly synced products not yet in local cache)
    try {
      window.app?.showLoading(true, 'جاري الاستعلام عن الباركود...');
      const res = await window.api.lookupBarcode(parsed.isScale ? parsed.itemCode : q);
      window.app?.showLoading(false);
      if (searchSeq !== this._auditSearchSeq) return;
      if (res && res.success && res.product) {
        this.hideSearchResults();
        this.upsertLocalProduct(res.product);
        this.loadProductToForm(res.product);
      } else {
        this.renderSearchResults([], q);
        if (!isLiveTyping) window.posScanner?.playErrorTone?.();
      }
    } catch (e) {
      window.app?.showLoading(false);
      window.app?.showToast('تعذر البحث في الشبكة', 'error');
    }

  }

  openNewProductForm() {
    this.selectedProduct = { isNew: true };
    const formBox = document.getElementById('inv-product-edit-form');
    const formTitle = document.getElementById('inv-form-title');
    if (!formBox) return;

    if (formTitle) {
      formTitle.innerHTML = `<i data-lucide="plus-circle" class="w-4 h-4 text-emerald-600"></i> إضافة صنف جديد مع التصنيف الأساسي والفرعي`;
    }

    const deleteBtn = document.getElementById('btn-delete-inv-prod');
    if (deleteBtn) deleteBtn.classList.add('hidden');

    // Reset fields with sensible defaults
    document.getElementById('inv-prod-name').value = '';
    document.getElementById('inv-prod-category').value = 'أجبان وألبان';
    this.onMainCategoryChanged();
    if (document.getElementById('inv-prod-subcategory')) {
      document.getElementById('inv-prod-subcategory').value = 'أجبان سورية وبلدية';
    }
    if (document.getElementById('inv-prod-unittype')) document.getElementById('inv-prod-unittype').value = 'piece';
    document.getElementById('inv-prod-price').value = '0.00';
    this.renderWeightOptionsEditor(false, []);
    document.getElementById('inv-prod-cost').value = '0.00';
    document.getElementById('inv-prod-stock').value = '10';
    this.originalStock = 10;
    this.pendingImageBase64 = null;
    this.pendingVariantImages = {};
    if (document.getElementById('inv-prod-old-price')) document.getElementById('inv-prod-old-price').value = '';
    if (document.getElementById('inv-prod-description')) document.getElementById('inv-prod-description').value = '';
    this.renderProductVariantsEditor([]);
    if (document.getElementById('inv-adj-cash-amount')) document.getElementById('inv-adj-cash-amount').value = '';
    if (document.getElementById('inv-adj-note')) document.getElementById('inv-adj-note').value = '';
    this.hideSearchResults();
    this.renderProductPhotoState('', []);
    this.onStockInputChanged();
    document.getElementById('inv-prod-barcode').value = '';
    document.getElementById('inv-prod-localcode').value = '';

    // Reset Pack Fields
    const chkPack = document.getElementById('inv-prod-haspack');
    if (chkPack) chkPack.checked = false;
    const packContainer = document.getElementById('inv-pack-fields-container');
    if (packContainer) {
      packContainer.classList.add('hidden');
      packContainer.style.display = 'none';
    }
    if (document.getElementById('inv-prod-packname')) document.getElementById('inv-prod-packname').value = '';
    if (document.getElementById('inv-prod-packbarcode')) document.getElementById('inv-prod-packbarcode').value = '';
    if (document.getElementById('inv-prod-packqty')) document.getElementById('inv-prod-packqty').value = '12';
    if (document.getElementById('inv-prod-packprice')) document.getElementById('inv-prod-packprice').value = '0.00';

    formBox.classList.remove('hidden');
    formBox.style.display = 'flex';
    formBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    document.getElementById('inv-prod-name')?.focus();

    if (window.lucide) window.lucide.createIcons();
  }

  closeForm() {
    const formBox = document.getElementById('inv-product-edit-form');
    if (formBox) {
      formBox.classList.add('hidden');
      formBox.style.display = 'none';
    }
  }

  scanBarcodeWithCamera() {
    this.isScanningToInputField = true;
    window.posScanner?.openCameraModal();
  }

  setScannedBarcode(barcode) {
    this.isScanningToInputField = false;
    const barcodeInput = document.getElementById('inv-prod-barcode');
    if (barcodeInput) {
      barcodeInput.value = barcode.trim();
      window.app?.showToast(`تم مسح الباركود: ${barcode} ✅`, 'success');
      barcodeInput.focus();
    }
  }

  generateRandomBarcode() {
    let code = '622' + Math.floor(100000000 + Math.random() * 900000000);
    const barcodeInput = document.getElementById('inv-prod-barcode');
    if (barcodeInput) {
      barcodeInput.value = code;
      window.app?.showToast(`تم توليد باركود تلقائي: ${code}`, 'info');
    }
  }

  togglePackFields() {
    const chk = document.getElementById('inv-prod-haspack');
    const container = document.getElementById('inv-pack-fields-container');
    if (!container) return;
    if (chk && chk.checked) {
      container.classList.remove('hidden');
      container.style.display = 'grid';
      document.getElementById('inv-prod-packname')?.focus();
    } else {
      container.classList.add('hidden');
      container.style.display = 'none';
    }
  }

  generateRandomPackBarcode() {
    let code = '6229' + Math.floor(10000000 + Math.random() * 90000000);
    const barcodeInput = document.getElementById('inv-prod-packbarcode');
    if (barcodeInput) {
      barcodeInput.value = code;
      window.app?.showToast(`تم توليد باركود دستة تلقائي: ${code}`, 'info');
    }
  }

  /* ==================== STOREFRONT WEIGHT OPTIONS (الأوزان المشهورة للمتجر) ==================== */
  getPopularWeightPresets() {
    return [
      { weight: 0.125, shortLabel: 'ثمن كيلو', label: 'ثمن كيلو (125 غرام)' },
      { weight: 0.25,  shortLabel: 'ربع كيلو', label: 'ربع كيلو (250 غرام)' },
      { weight: 0.5,   shortLabel: 'نصف كيلو', label: 'نصف كيلو (500 غرام)' },
      { weight: 0.75,  shortLabel: '3/4 كيلو', label: '3/4 كيلو (750 غرام)' },
      { weight: 1.0,   shortLabel: 'كيلو كامل', label: 'كيلو كامل (1000 غرام)' },
    ];
  }

  normalizeWeightOptionsArray(raw) {
    let arr = raw;
    if (typeof arr === 'string' && arr.trim() !== '') {
      try { arr = JSON.parse(arr); } catch (e) { arr = []; }
    }
    if (!Array.isArray(arr)) return [];
    return arr
      .map(it => ({ weight: parseFloat(it?.weight || 0), label: String(it?.label || '').trim() }))
      .filter(it => it.weight > 0 && it.label !== '');
  }

  renderWeightOptionsEditor(isWeight, rawWeightOptions = []) {
    const card = document.getElementById('inv-weight-options-card');
    const hint = document.getElementById('inv-convert-to-weight-hint');
    const grid = document.getElementById('inv-popular-weights-grid');
    const customList = document.getElementById('inv-custom-weights-list');

    if (card) {
      if (isWeight) card.classList.remove('hidden');
      else card.classList.add('hidden');
    }
    if (hint) {
      if (isWeight) hint.classList.add('hidden');
      else hint.classList.remove('hidden');
    }
    if (!grid) return;

    const presets = this.getPopularWeightPresets();
    const saved = this.normalizeWeightOptionsArray(rawWeightOptions);
    // If product is weight-based and has no explicit list yet, default to the 4 standard weights (quarter, half, 3/4, kilo)
    const activeList = saved.length > 0 ? saved : (isWeight ? presets.filter(p => p.weight >= 0.25) : presets.filter(p => p.weight >= 0.25));

    const isPresetChecked = (pw) => activeList.some(it => Math.abs(it.weight - pw) < 0.002);

    grid.innerHTML = presets.map(p => {
      const checked = isPresetChecked(p.weight);
      return `
        <label class="inv-weight-preset-card cursor-pointer flex flex-col items-center justify-center text-center gap-1 p-2.5 rounded-xl border-2 transition select-none ${checked ? 'border-amber-500 bg-white dark:bg-gray-800 ring-2 ring-amber-400/40 shadow-xs' : 'border-gray-200 dark:border-gray-600 bg-white/60 dark:bg-gray-700/40 opacity-75'}">
          <div class="flex items-center gap-1.5">
            <input type="checkbox" class="inv-weight-preset-chk w-4 h-4 accent-amber-600 rounded" data-weight="${p.weight}" data-label="${this.escapeHtmlStr(p.label)}" ${checked ? 'checked' : ''} onchange="window.inventoryController.onWeightPresetToggle(this)">
            <span class="text-xs font-extrabold text-gray-900 dark:text-white">${p.shortLabel}</span>
          </div>
          <span class="text-[10px] text-gray-500 dark:text-gray-400">${Math.round(p.weight * 1000)} جم</span>
          <span class="inv-weight-calc-price text-[11px] font-mono font-black px-2 py-0.5 rounded-md bg-amber-100 dark:bg-amber-900/50 text-amber-800 dark:text-amber-300" data-weight="${p.weight}">0.00 ج.م</span>
        </label>
      `;
    }).join('');

    if (customList) {
      customList.innerHTML = '';
      const extras = saved.filter(it => !presets.some(p => Math.abs(p.weight - it.weight) < 0.002));
      extras.forEach(ex => this.addCustomWeightRow(ex.weight, ex.label));
    }

    this.updateWeightPricesPreview();
  }

  onWeightPresetToggle(chk) {
    const label = chk.closest('.inv-weight-preset-card');
    if (!label) return;
    if (chk.checked) {
      label.className = 'inv-weight-preset-card cursor-pointer flex flex-col items-center justify-center text-center gap-1 p-2.5 rounded-xl border-2 transition select-none border-amber-500 bg-white dark:bg-gray-800 ring-2 ring-amber-400/40 shadow-xs';
    } else {
      label.className = 'inv-weight-preset-card cursor-pointer flex flex-col items-center justify-center text-center gap-1 p-2.5 rounded-xl border-2 transition select-none border-gray-200 dark:border-gray-600 bg-white/60 dark:bg-gray-700/40 opacity-75';
    }
  }

  onUnitTypeChanged(val) {
    const isWeight = val === 'weight' || val === 'وزن';
    const card = document.getElementById('inv-weight-options-card');
    const hint = document.getElementById('inv-convert-to-weight-hint');
    if (card) {
      if (isWeight) card.classList.remove('hidden');
      else card.classList.add('hidden');
    }
    if (hint) {
      if (isWeight) hint.classList.add('hidden');
      else hint.classList.remove('hidden');
    }
    if (isWeight && document.querySelectorAll('#inv-popular-weights-grid .inv-weight-preset-chk').length === 0) {
      this.renderWeightOptionsEditor(true, this.selectedProduct?.weight_options || []);
    } else {
      this.updateWeightPricesPreview();
    }
  }

  convertToWeightAndOpenOptions() {
    const sel = document.getElementById('inv-prod-unittype');
    if (sel) sel.value = 'weight';
    this.renderWeightOptionsEditor(true, this.selectedProduct?.weight_options || []);
    document.getElementById('inv-weight-options-card')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  applyWeightPreset(mode) {
    const chks = document.querySelectorAll('#inv-popular-weights-grid .inv-weight-preset-chk');
    const allowMap = {
      all: [0.125, 0.25, 0.5, 0.75, 1.0],
      quarter_half_kilo: [0.25, 0.5, 1.0],
      half_kilo: [0.5, 1.0],
      quarter_half: [0.25, 0.5],
      clear: [],
    };
    const allowed = allowMap[mode] || [];
    chks.forEach(chk => {
      const w = parseFloat(chk.getAttribute('data-weight') || 0);
      chk.checked = allowed.some(a => Math.abs(a - w) < 0.002);
      this.onWeightPresetToggle(chk);
    });
    if (mode === 'clear') {
      const customList = document.getElementById('inv-custom-weights-list');
      if (customList) customList.innerHTML = '';
    }
  }

  addCustomWeightRow(weightVal = '', label = '') {
    const list = document.getElementById('inv-custom-weights-list');
    if (!list) return;
    const row = document.createElement('div');
    row.className = 'inv-custom-weight-row grid grid-cols-12 gap-1.5 items-center bg-white dark:bg-gray-800 p-2 rounded-xl border border-amber-200 dark:border-amber-700';
    row.innerHTML = `
      <input type="number" step="0.001" min="0.01" class="inv-cw-val col-span-3 bg-gray-50 dark:bg-gray-700 border border-gray-200 dark:border-gray-600 rounded-lg px-2 py-1.5 text-[11px] font-mono font-bold text-center" value="${weightVal}" placeholder="كجم" oninput="window.inventoryController.updateWeightPricesPreview()">
      <input type="text" class="inv-cw-lbl col-span-5 bg-gray-50 dark:bg-gray-700 border border-gray-200 dark:border-gray-600 rounded-lg px-2 py-1.5 text-[11px] font-semibold" value="${this.escapeHtmlStr(label)}" placeholder="مثال: 1.5 كيلو">
      <span class="inv-cw-price col-span-3 text-[11px] font-mono font-bold text-amber-700 dark:text-amber-300 text-center">0.00 ج.م</span>
      <button type="button" onclick="this.closest('.inv-custom-weight-row')?.remove()" class="col-span-1 h-7 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 text-xs font-bold flex items-center justify-center">✕</button>
    `;
    list.appendChild(row);
    this.updateWeightPricesPreview();
  }

  updateWeightPricesPreview() {
    const basePrice = parseFloat(document.getElementById('inv-prod-price')?.value || 0) || 0;
    const disp = document.getElementById('inv-weight-base-price');
    if (disp) disp.textContent = basePrice.toFixed(2);
    document.querySelectorAll('#inv-popular-weights-grid .inv-weight-calc-price').forEach(sp => {
      const w = parseFloat(sp.getAttribute('data-weight') || 0);
      sp.textContent = (basePrice * w).toFixed(2) + ' ج.م';
    });
    document.querySelectorAll('#inv-custom-weights-list .inv-custom-weight-row').forEach(r => {
      const w = parseFloat(r.querySelector('.inv-cw-val')?.value || 0) || 0;
      const pEl = r.querySelector('.inv-cw-price');
      if (pEl) pEl.textContent = (basePrice * w).toFixed(2) + ' ج.م';
    });
  }

  collectWeightOptionsFromForm() {
    const out = [];
    document.querySelectorAll('#inv-popular-weights-grid .inv-weight-preset-chk:checked').forEach(chk => {
      const w = parseFloat(chk.getAttribute('data-weight') || 0);
      const lbl = chk.getAttribute('data-label') || '';
      if (w > 0 && lbl) out.push({ weight: Math.round(w * 1000) / 1000, label: lbl });
    });
    document.querySelectorAll('#inv-custom-weights-list .inv-custom-weight-row').forEach(r => {
      const w = parseFloat(r.querySelector('.inv-cw-val')?.value || 0) || 0;
      const lbl = r.querySelector('.inv-cw-lbl')?.value.trim() || '';
      if (w > 0 && lbl) out.push({ weight: Math.round(w * 1000) / 1000, label: lbl });
    });
    out.sort((a, b) => a.weight - b.weight);
    return out;
  }

  /* ==================== STOREFRONT FLAVORS / SCENTS / VARIANTS (الأطعمة والروائح مع صورة لكل خيار) ==================== */
  renderProductVariantsEditor(variants = []) {
    const container = document.getElementById('inv-prod-variants-list');
    const emptyMsg = document.getElementById('inv-prod-variants-empty');
    if (!container) return;
    container.innerHTML = '';
    const list = Array.isArray(variants) ? variants : [];
    if (list.length === 0) {
      if (emptyMsg) emptyMsg.classList.remove('hidden');
      return;
    }
    if (emptyMsg) emptyMsg.classList.add('hidden');
    list.forEach(v => {
      this.addProductVariantRow(
        v.variant_type || v.type || 'الطعم',
        v.variant_name || v.name || '',
        v.price_modifier ?? v.price ?? 0,
        v.stock ?? 100,
        v.image_url || v.image || ''
      );
    });
  }

  resolveVariantThumbSrc(imgUrl) {
    const raw = String(imgUrl || '').trim();
    if (!raw) return '';
    if (raw.startsWith('data:') || raw.startsWith('http://') || raw.startsWith('https://') || raw.startsWith('/')) {
      return raw;
    }
    return '../' + raw.replace(/^\.\//, '');
  }

  getCurrentMainImageForVariant() {
    const raw = String(this.selectedProduct?.image_url || '').trim();
    return this.isRealImageUrl(raw) ? raw : '';
  }

  applyMainImageToFirstVariantIfEmpty(imgUrl) {
    const clean = String(imgUrl || '').trim();
    if (!clean || !this.isRealImageUrl(clean)) return;
    const firstRow = document.querySelector('#inv-prod-variants-list .inv-variant-row');
    if (!firstRow) return;
    const hiddenEl = firstRow.querySelector('.inv-var-image');
    if (hiddenEl && hiddenEl.value.trim()) return;
    const thumb = firstRow.querySelector('.inv-var-thumb');
    const statusEl = firstRow.querySelector('.inv-var-img-status');
    const clearBtn = firstRow.querySelector('.inv-var-clear-img');
    if (hiddenEl) hiddenEl.value = clean;
    if (thumb) { thumb.src = this.resolveVariantThumbSrc(clean); thumb.classList.remove('hidden'); }
    if (clearBtn) clearBtn.classList.remove('hidden');
    if (statusEl) {
      statusEl.textContent = 'صورة المنتج الرئيسية (تلقائي) ✓';
      statusEl.className = 'inv-var-img-status text-[10px] font-bold text-emerald-600 dark:text-emerald-400';
    }
    const nameInput = firstRow.querySelector('.inv-var-name');
    if (nameInput && !nameInput.value.trim()) {
      const vType = firstRow.querySelector('.inv-var-type')?.value || 'الطعم';
      if (vType === 'الرائحة') nameInput.value = 'رائحة أساسية';
      else if (vType === 'النكهة') nameInput.value = 'نكهة أساسية';
      else if (vType === 'الطعم') nameInput.value = 'طعم أساسي';
      else nameInput.value = 'خيار أساسي';
    }
  }

  addProductVariantRow(type = 'الطعم', name = '', priceMod = 0, stock = 100, imageUrl = '') {
    const container = document.getElementById('inv-prod-variants-list');
    const emptyMsg = document.getElementById('inv-prod-variants-empty');
    if (!container) return;
    if (emptyMsg) emptyMsg.classList.add('hidden');

    const isFirstRow = container.children.length === 0;
    let effectiveImage = String(imageUrl || '').trim();
    let effectiveName = String(name || '').trim();
    let autoFromMain = false;
    if (!effectiveImage && isFirstRow) {
      const mainImg = this.getCurrentMainImageForVariant();
      if (mainImg) {
        effectiveImage = mainImg;
        autoFromMain = true;
      }
    }
    if (!effectiveName && isFirstRow && autoFromMain) {
      if (type === 'الرائحة') effectiveName = 'رائحة أساسية';
      else if (type === 'النكهة') effectiveName = 'نكهة أساسية';
      else if (type === 'الطعم') effectiveName = 'طعم أساسي';
      else effectiveName = 'خيار أساسي';
    }

    const rowKey = 'vk_' + Date.now() + '_' + Math.random().toString(36).slice(2, 7);
    const row = document.createElement('div');
    row.dataset.rowKey = rowKey;
    row.className = 'inv-variant-row flex flex-col gap-1.5 bg-gray-50 dark:bg-gray-700/50 p-2 rounded-xl border border-gray-200 dark:border-gray-600';
    const types = ['الطعم', 'الرائحة', 'النكهة', 'الحجم', 'اللون', 'المقاس', 'النوع'];
    const opts = types.map(t => `<option value="${t}" ${t === type ? 'selected' : ''}>${t}</option>`).join('');
    const hasImg = effectiveImage !== '';
    const thumbSrc = hasImg ? this.resolveVariantThumbSrc(effectiveImage) : '';

    row.innerHTML = `
      <div class="grid grid-cols-12 gap-1.5 items-center">
        <select class="inv-var-type col-span-3 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-600 rounded-lg px-1.5 py-1.5 text-[11px] font-bold">
          ${opts}
        </select>
        <input type="text" class="inv-var-name col-span-5 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-600 rounded-lg px-2 py-1.5 text-[11px] font-semibold" value="${this.escapeHtmlStr(effectiveName)}" placeholder="شوكولاتة / ليمون / لافندر">
        <input type="number" step="0.01" class="inv-var-price col-span-3 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-600 rounded-lg px-1.5 py-1.5 text-[11px] font-mono text-center" value="${parseFloat(priceMod || 0) || 0}" placeholder="+سعر" title="فرق السعر الإضافي (0 إذا نفس السعر)">
        <input type="hidden" class="inv-var-stock" value="${parseInt(stock, 10) || 100}">
        <input type="hidden" class="inv-var-image" value="${this.escapeHtmlStr(effectiveImage)}">
        <button type="button" onclick="window.inventoryController.removeVariantRowEl(this)" class="col-span-1 h-7 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 text-xs font-bold flex items-center justify-center" title="حذف">✕</button>
      </div>
      <div class="flex items-center justify-between gap-2 px-1">
        <div class="flex items-center gap-2">
          <img src="${thumbSrc}" class="inv-var-thumb w-9 h-9 rounded-lg object-cover border border-gray-300 dark:border-gray-500 bg-white ${hasImg ? '' : 'hidden'}" alt="">
          <span class="inv-var-img-status text-[10px] font-bold ${hasImg ? 'text-emerald-600 dark:text-emerald-400' : 'text-gray-400'}">${autoFromMain ? 'صورة المنتج الرئيسية (تلقائي) ✓' : (hasImg ? 'صورة الخيار جاهزة ✓' : 'بدون صورة منفصلة')}</span>
        </div>
        <div class="flex items-center gap-1 flex-wrap justify-end">
          <label class="cursor-pointer px-2 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-[10px] font-bold flex items-center gap-1 transition shadow-2xs" title="تصوير مباشر بالكاميرا">
            <span>📷</span>
            <span>تصوير</span>
            <input type="file" accept="image/*" capture="environment" class="hidden" onchange="window.inventoryController.handleVariantImageSelected(this)">
          </label>
          <label class="cursor-pointer px-2 py-1 rounded-lg bg-indigo-50 hover:bg-indigo-100 dark:bg-indigo-950 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-700 text-[10px] font-bold flex items-center gap-1 transition" title="اختيار من معرض الصور">
            <span>🖼️</span>
            <span>معرض</span>
            <input type="file" accept="image/*" class="hidden" onchange="window.inventoryController.handleVariantImageSelected(this)">
          </label>
          <button type="button" onclick="window.inventoryController.clearVariantRowImage(this)" class="inv-var-clear-img px-1.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 text-[10px] font-bold ${hasImg ? '' : 'hidden'}" title="حذف صورة الخيار">×</button>
        </div>
      </div>
    `;
    container.appendChild(row);
  }

  removeVariantRowEl(btn) {
    const row = btn.closest('.inv-variant-row');
    if (row) {
      const rk = row.dataset.rowKey;
      if (rk && this.pendingVariantImages) delete this.pendingVariantImages[rk];
      row.remove();
    }
    this.refreshVariantsEmptyState();
  }

  async handleVariantImageSelected(inputEl) {
    const file = inputEl?.files?.[0];
    const row = inputEl?.closest('.inv-variant-row');
    if (!file || !row) return;
    const rk = row.dataset.rowKey || '';
    const thumb = row.querySelector('.inv-var-thumb');
    const statusEl = row.querySelector('.inv-var-img-status');
    const hiddenEl = row.querySelector('.inv-var-image');
    const clearBtn = row.querySelector('.inv-var-clear-img');

    try {
      const b64 = await this.compressImageToBase64(file, 1000, 0.86);
      if (thumb) { thumb.src = b64; thumb.classList.remove('hidden'); }
      if (clearBtn) clearBtn.classList.remove('hidden');

      if (!this.selectedProduct || !this.selectedProduct.id || this.selectedProduct.isNew) {
        if (!this.pendingVariantImages) this.pendingVariantImages = {};
        if (rk) this.pendingVariantImages[rk] = b64;
        if (statusEl) {
          statusEl.textContent = 'جاهزة للرفع مع الحفظ 📷';
          statusEl.className = 'inv-var-img-status text-[10px] font-bold text-amber-600 dark:text-amber-400';
        }
        inputEl.value = '';
        return;
      }

      if (statusEl) {
        statusEl.textContent = 'جاري رفع الصورة...';
        statusEl.className = 'inv-var-img-status text-[10px] font-bold text-indigo-600';
      }
      window.app?.showLoading(true, 'جاري رفع صورة الخيار...');
      const res = await window.api.uploadProductImage({
        product_id: this.selectedProduct.id,
        image_base64: b64,
        set_main: false,
        variant_only: true,
      });
      window.app?.showLoading(false);
      inputEl.value = '';

      if (res && res.success) {
        const savedPath = res.uploaded_path || res.image_url || '';
        if (hiddenEl) hiddenEl.value = savedPath;
        if (thumb && savedPath) thumb.src = this.resolveVariantThumbSrc(savedPath);
        if (statusEl) {
          statusEl.textContent = 'تم رفع الصورة ✓ (اضغط حفظ لتثبيت الخيار)';
          statusEl.className = 'inv-var-img-status text-[10px] font-bold text-emerald-600 dark:text-emerald-400';
        }
        if (res.auto_promoted_main && res.product_main_image) {
          this.selectedProduct.image_url = res.product_main_image;
          this.selectedProduct.has_real_image = true;
          this.renderProductPhotoState(res.product_main_image, res.gallery || []);
        }
        window.posScanner?.playSuccessBeep?.();
        window.app?.showToast('📷 تم رفع صورة الخيار بنجاح — اضغط حفظ الصنف لتأكيدها بالمتجر!', 'success');
      } else {
        if (statusEl) {
          statusEl.textContent = 'فشل رفع الصورة';
          statusEl.className = 'inv-var-img-status text-[10px] font-bold text-rose-600';
        }
        window.app?.showToast(res?.error || 'تعذر رفع صورة الخيار', 'error');
      }
    } catch (err) {
      window.app?.showLoading(false);
      window.app?.showToast('خطأ في رفع صورة الخيار: ' + err.message, 'error');
    }
  }

  clearVariantRowImage(btn) {
    const row = btn.closest('.inv-variant-row');
    if (!row) return;
    const rk = row.dataset.rowKey;
    if (rk && this.pendingVariantImages) delete this.pendingVariantImages[rk];
    const thumb = row.querySelector('.inv-var-thumb');
    const statusEl = row.querySelector('.inv-var-img-status');
    const hiddenEl = row.querySelector('.inv-var-image');
    if (thumb) { thumb.src = ''; thumb.classList.add('hidden'); }
    if (hiddenEl) hiddenEl.value = '';
    if (statusEl) {
      statusEl.textContent = 'بدون صورة منفصلة';
      statusEl.className = 'inv-var-img-status text-[10px] font-bold text-gray-400';
    }
    btn.classList.add('hidden');
  }

  addTwoFlavorRowsQuick() {
    const container = document.getElementById('inv-prod-variants-list');
    const wasEmpty = container ? container.children.length === 0 : false;
    const hasMain = !!this.getCurrentMainImageForVariant();
    this.addProductVariantRow('الطعم', (wasEmpty && hasMain) ? 'طعم أساسي' : '', 0, 100, '');
    this.addProductVariantRow('الطعم', '', 0, 100, '');
    const inputs = document.querySelectorAll('#inv-prod-variants-list .inv-var-name');
    if (wasEmpty && hasMain && inputs.length >= 2) {
      inputs[inputs.length - 1].focus();
    } else if (inputs.length >= 2) {
      inputs[inputs.length - 2].focus();
    }
  }

  addScentRowsQuick() {
    this.addProductVariantRow('الرائحة', 'ليمون', 0, 100, '');
    this.addProductVariantRow('الرائحة', 'فانيليا', 0, 100, '');
    this.addProductVariantRow('الرائحة', 'لافندر', 0, 100, '');
  }

  refreshVariantsEmptyState() {
    const container = document.getElementById('inv-prod-variants-list');
    const emptyMsg = document.getElementById('inv-prod-variants-empty');
    if (container && emptyMsg) {
      if (container.children.length === 0) emptyMsg.classList.remove('hidden');
      else emptyMsg.classList.add('hidden');
    }
  }

  collectProductVariantsFromForm() {
    const rows = document.querySelectorAll('#inv-prod-variants-list .inv-variant-row');
    const out = [];
    rows.forEach(r => {
      const vName = r.querySelector('.inv-var-name')?.value.trim() || '';
      if (!vName) return;
      const vType = r.querySelector('.inv-var-type')?.value || 'الطعم';
      const vPrice = parseFloat(r.querySelector('.inv-var-price')?.value || 0) || 0;
      const vStock = parseInt(r.querySelector('.inv-var-stock')?.value || 100, 10) || 100;
      const vImage = r.querySelector('.inv-var-image')?.value.trim() || '';
      out.push({
        variant_type: vType,
        variant_name: vName,
        price_modifier: vPrice,
        stock: vStock,
        image_url: vImage,
        _rowKey: r.dataset.rowKey || '',
      });
    });
    return out;
  }

  scanPackBarcodeWithCamera() {
    this.isScanningToPackField = true;
    window.posScanner?.openCameraModal();
  }

  setScannedPackBarcode(barcode) {
    this.isScanningToPackField = false;
    const input = document.getElementById('inv-prod-packbarcode');
    if (input) {
      input.value = barcode.trim();
      window.app?.showToast(`تم مسح باركود الدستة: ${barcode} ✅`, 'success');
      input.focus();
    }
  }

  loadProductToForm(p) {
    this.selectedProduct = p;
    const formBox = document.getElementById('inv-product-edit-form');
    const formTitle = document.getElementById('inv-form-title');
    const deleteBtn = document.getElementById('btn-delete-inv-prod');
    if (!formBox) return;

    if (formTitle) {
      formTitle.innerHTML = `<i data-lucide="edit-3" class="w-4 h-4 text-indigo-600"></i> تعديل بيانات الصنف (${p.name})`;
    }

    if (deleteBtn) {
      deleteBtn.classList.remove('hidden');
    }

    formBox.classList.remove('hidden');
    formBox.style.display = 'flex';

    // Fill form fields
    document.getElementById('inv-prod-name').value = p.name || '';
    document.getElementById('inv-prod-category').value = p.category || 'عام';
    this.onMainCategoryChanged();
    
    if (document.getElementById('inv-prod-subcategory')) {
      document.getElementById('inv-prod-subcategory').value = p.sub_category || p.subcategory || '';
    }

    const resolvedIsWeight = (p.is_weight_based == 1 || p.unit_type === 'weight' || p.unit_type === 'وزن' || p.unit === 'كجم' || p.is_weight === true);
    if (document.getElementById('inv-prod-unittype')) {
      document.getElementById('inv-prod-unittype').value = resolvedIsWeight ? 'weight' : 'piece';
    }
    document.getElementById('inv-prod-price').value = parseFloat(p.price || 0).toFixed(2);
    document.getElementById('inv-prod-cost').value = parseFloat(p.cost || 0).toFixed(2);
    document.getElementById('inv-prod-stock').value = parseFloat(p.stock || 0);
    this.renderWeightOptionsEditor(resolvedIsWeight, p.weight_options || []);
    this.originalStock = parseFloat(p.stock || 0) || 0;
    this.pendingImageBase64 = null;
    this.pendingVariantImages = {};
    if (document.getElementById('inv-prod-old-price')) {
      document.getElementById('inv-prod-old-price').value = (p.old_price !== null && p.old_price !== undefined && p.old_price !== '') ? parseFloat(p.old_price) : '';
    }
    if (document.getElementById('inv-prod-description')) {
      document.getElementById('inv-prod-description').value = p.description || '';
    }
    this.renderProductVariantsEditor(Array.isArray(p.variants) ? p.variants : []);
    if (document.getElementById('inv-adj-cash-amount')) document.getElementById('inv-adj-cash-amount').value = '';
    if (document.getElementById('inv-adj-note')) document.getElementById('inv-adj-note').value = '';
    this.renderProductPhotoState(p.image_url || p.image || '', p.gallery || []);
    this.onStockInputChanged();
    document.getElementById('inv-prod-barcode').value = p.barcode || '';
    document.getElementById('inv-prod-localcode').value = p.local_code || '';

    // Populate Pack Fields
    const hasPack = p.has_pack == 1 || p.has_pack === true || p.has_pack === '1';
    const chkPack = document.getElementById('inv-prod-haspack');
    if (chkPack) chkPack.checked = !!hasPack;
    const packContainer = document.getElementById('inv-pack-fields-container');
    if (packContainer) {
      if (hasPack) {
        packContainer.classList.remove('hidden');
        packContainer.style.display = 'grid';
      } else {
        packContainer.classList.add('hidden');
        packContainer.style.display = 'none';
      }
    }
    if (document.getElementById('inv-prod-packname')) document.getElementById('inv-prod-packname').value = p.pack_name || '';
    if (document.getElementById('inv-prod-packbarcode')) document.getElementById('inv-prod-packbarcode').value = p.pack_barcode || '';
    if (document.getElementById('inv-prod-packqty')) document.getElementById('inv-prod-packqty').value = p.pack_qty || 12;
    if (document.getElementById('inv-prod-packprice')) document.getElementById('inv-prod-packprice').value = parseFloat(p.pack_price || 0).toFixed(2);

    formBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    window.posScanner?.playSuccessBeep();
    if (window.lucide) window.lucide.createIcons();
  }

  async deleteSelectedProduct() {
    if (!this.selectedProduct || this.selectedProduct.isNew) return;

    const prodName = this.selectedProduct.name || 'الصنف المحدد';
    if (!confirm(`هل أنت متأكد من حذف الصنف (${prodName}) نهائياً من النظام والسيرفر؟`)) {
      return;
    }

    const prodId = this.selectedProduct.id;
    const barcode = this.selectedProduct.barcode;

    try {
      window.app?.showLoading(true, 'جاري حذف الصنف من السيرفر...');
      try {
        await window.api.deleteProduct(prodId, barcode);
      } catch (e) {
        console.warn('Server delete error, removing locally:', e);
      }
      window.app?.showLoading(false);

      // Remove from local catalog
      window.app.products = window.app.products.filter(p => p.id !== prodId && (!barcode || p.barcode !== barcode));
      localStorage.setItem('syrian_home_products', JSON.stringify(window.app.products));

      // Refresh UI
      window.app.extractCategories();
      window.app.renderCategories();
      window.app.renderProducts();

      this.closeForm();
      window.posScanner?.playSuccessBeep();
      window.app?.showToast(`تم حذف الصنف (${prodName}) بنجاح 🗑️`, 'info');
    } catch (err) {
      window.app?.showLoading(false);
      window.app?.showToast(`خطأ أثناء الحذف: ${err.message}`, 'error');
    }
  }

  adjustStock(delta) {
    const input = document.getElementById('inv-prod-stock');
    if (input) {
      const current = parseFloat(input.value || 0);
      input.value = Math.max(-99999, current + delta);
      this.onStockInputChanged();
    }
  }

  async saveProductChanges() {
    if (!this.selectedProduct) return;

    const name = document.getElementById('inv-prod-name')?.value.trim();
    const category = document.getElementById('inv-prod-category')?.value.trim() || 'عام';
    const subCategory = document.getElementById('inv-prod-subcategory')?.value.trim() || '';
    const unitType = document.getElementById('inv-prod-unittype')?.value || 'piece';
    const price = parseFloat(document.getElementById('inv-prod-price')?.value || 0);
    const cost = parseFloat(document.getElementById('inv-prod-cost')?.value || 0);
    const stock = parseFloat(document.getElementById('inv-prod-stock')?.value || 0);
    const barcode = document.getElementById('inv-prod-barcode')?.value.trim() || '';
    const localCode = document.getElementById('inv-prod-localcode')?.value.trim() || '';

    // Pack / Dozen Fields
    const hasPack = document.getElementById('inv-prod-haspack')?.checked ? 1 : 0;
    const packName = document.getElementById('inv-prod-packname')?.value.trim() || '';
    const packBarcode = document.getElementById('inv-prod-packbarcode')?.value.trim() || '';
    const packQty = parseFloat(document.getElementById('inv-prod-packqty')?.value || 12);
    const packPrice = parseFloat(document.getElementById('inv-prod-packprice')?.value || 0);

    if (!name) {
      window.app?.showToast('اسم المنتج مطلوب!', 'error');
      return;
    }

    const oldPriceRaw = document.getElementById('inv-prod-old-price')?.value;
    const oldPriceVal = oldPriceRaw !== '' && oldPriceRaw !== undefined ? parseFloat(oldPriceRaw) : null;
    const descriptionVal = document.getElementById('inv-prod-description')?.value.trim() || '';
    const variantsList = this.collectProductVariantsFromForm();
    const isWeightSelected = (unitType === 'weight');
    const weightOptionsList = isWeightSelected ? this.collectWeightOptionsFromForm() : [];
    if (isWeightSelected && weightOptionsList.length === 0) {
      window.app?.showToast('⚠️ اختر وزناً واحداً على الأقل من الأوزان المشهورة (مثل نصف كيلو أو كيلو)!', 'error');
      document.getElementById('inv-weight-options-card')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      return;
    }
    const stockChanged = !!(this.selectedProduct?.id && !this.selectedProduct?.isNew && Math.abs(stock - (parseFloat(this.originalStock || 0) || 0)) >= 0.0005);
    const adjReason = document.getElementById('inv-adj-reason')?.value || '';
    const adjCashRaw = document.getElementById('inv-adj-cash-amount')?.value;
    const adjNote = document.getElementById('inv-adj-note')?.value.trim() || '';
    const cashierName = window.authManager?.currentUser?.name || window.app?.cashierName || 'كاشير الجرد';

    const payload = {
      id: this.selectedProduct.id,
      name: name,
      category: category,
      sub_category: subCategory,
      subcategory: subCategory,
      unit_type: unitType,
      unit: isWeightSelected ? 'كيلو' : 'قطعة',
      is_weight_based: isWeightSelected ? 1 : 0,
      weight_unit: 'كيلو',
      weight_options: weightOptionsList,
      price: price,
      old_price: oldPriceVal,
      cost: cost,
      stock: stock,
      barcode: barcode,
      local_code: localCode,
      all_barcodes: this.selectedProduct?.all_barcodes || barcode,
      description: descriptionVal,
      variants: variantsList,
      has_pack: hasPack,
      pack_name: packName,
      pack_barcode: packBarcode,
      pack_qty: packQty,
      pack_price: packPrice,
      track_adjustment: stockChanged,
      adjustment_reason: stockChanged ? adjReason : '',
      adjustment_cash_amount: stockChanged && adjCashRaw !== '' && adjCashRaw !== undefined ? parseFloat(adjCashRaw) : null,
      adjustment_note: stockChanged ? adjNote : '',
      cashier_name: cashierName,
    };

    // Save unit type mapping in persistent local store so it NEVER reverts on refresh
    window.syncManager?.setProductUnitType(this.selectedProduct.id, unitType);
    window.syncManager?.setProductUnitType({ id: this.selectedProduct.id, local_code: localCode, barcode: barcode }, unitType);

    const isWeight = unitType === 'weight';
    const normalizedProd = {
      ...this.selectedProduct,
      ...payload,
      unit_type: unitType,
      unit: isWeight ? 'كجم' : 'قطعة',
      is_weight: isWeight,
      is_weight_based: isWeight ? 1 : 0,
      weight_options: weightOptionsList,
      has_pack: hasPack,
      pack_name: packName,
      pack_barcode: packBarcode,
      pack_qty: packQty,
      pack_price: packPrice
    };

    try {
      window.app?.showLoading(true, 'جاري حفظ التعديلات في السيرفر وتحديث الكتالوج...');
      const res = await window.api.syncProduct(payload);
      window.app?.showLoading(false);

      if (res && res.success) {
        window.posScanner?.playSuccessBeep();
        const msgText = (res.adjustment && res.adjustment.adjusted && res.message)
          ? res.message
          : (this.selectedProduct.isNew ? 'تم إضافة الصنف (' + name + ') بنجاح ✅' : 'تم تحديث بيانات الصنف (' + name + ') بنجاح ✅');
        window.app?.showToast(msgText, 'success');

        const newId = res.product_id || (this.selectedProduct.id || Date.now());
        let finalImgUrl = (res.image_url !== undefined) ? res.image_url : (this.selectedProduct.image_url || '');
        let finalHasImg = (res.has_real_image !== undefined) ? !!res.has_real_image : this.isRealImageUrl(finalImgUrl);
        if (this.pendingImageBase64 && newId) {
          try {
            const upRes = await window.api.uploadProductImage({ product_id: newId, image_base64: this.pendingImageBase64, set_main: true });
            if (upRes && upRes.success) {
              finalImgUrl = upRes.image_url || finalImgUrl;
              finalHasImg = true;
              window.app?.showToast('📷 تم رفع الصورة ونشر المنتج على المتجر!', 'success');
            }
          } catch (upErr) {}
          this.pendingImageBase64 = null;
        }
        let finalVariants = Array.isArray(res.variants) ? res.variants : variantsList;
        // Upload any pending per-variant photos captured before a brand-new product had an ID
        const pendingKeys = Object.keys(this.pendingVariantImages || {});
        if (pendingKeys.length > 0 && newId) {
          let anyVarImgUploaded = false;
          const patchedVariants = [];
          for (const v of variantsList) {
            const copy = { ...v };
            const b64 = v._rowKey ? this.pendingVariantImages[v._rowKey] : null;
            if (b64) {
              try {
                const vUp = await window.api.uploadProductImage({
                  product_id: newId,
                  image_base64: b64,
                  set_main: false,
                  variant_only: true,
                });
                if (vUp && vUp.success) {
                  copy.image_url = vUp.uploaded_path || vUp.image_url || '';
                  anyVarImgUploaded = true;
                  if (vUp.auto_promoted_main && vUp.product_main_image) {
                    finalImgUrl = vUp.product_main_image;
                    finalHasImg = true;
                  }
                }
              } catch (ve) {}
            }
            delete copy._rowKey;
            patchedVariants.push(copy);
          }
          if (anyVarImgUploaded) {
            try {
              const svRes = await window.api.post('save_product_variants', { product_id: newId, variants: patchedVariants });
              if (svRes && svRes.success && Array.isArray(svRes.variants)) {
                finalVariants = svRes.variants;
              } else {
                finalVariants = patchedVariants;
              }
            } catch (se) {
              finalVariants = patchedVariants;
            }
          }
          this.pendingVariantImages = {};
        }

        this.originalStock = stock;
        const fullProd = { ...normalizedProd, id: newId, image_url: finalImgUrl, has_real_image: finalHasImg, variants: finalVariants };

        // Update or insert into local products list
        const idx = window.app.products.findIndex(p => (this.selectedProduct.id && p.id === this.selectedProduct.id) || (barcode && p.barcode === barcode));
        if (idx > -1) {
          window.app.products[idx] = { ...window.app.products[idx], ...fullProd };
        } else {
          window.app.products.unshift(fullProd);
        }

        // Save & Refresh Catalog
        localStorage.setItem('syrian_home_products', JSON.stringify(window.app.products));
        window.categoryController?.registerCategoryIfNew(category, subCategory);
        window.app?.extractTaxonomy();
        window.app?.renderCategories();
        window.app?.renderProducts();

        // Hide form
        document.getElementById('inv-product-edit-form')?.classList.add('hidden');
        if (document.getElementById('inv-search-input')) {
          document.getElementById('inv-search-input').value = '';
        }
      } else {
        throw new Error(res.error || res.message || 'فشل حفظ التعديلات');
      }
    } catch (err) {
      window.app?.showLoading(false);
      
      // Offline fallback: save locally and queue for background sync
      window.syncManager?.queueProduct(payload);
      window.posScanner?.playSuccessBeep();
      window.app?.showToast(`تم حفظ الصنف (${name}) محلياً (وضع أوفلاين) وستتم مزامنته عند عودة الإنترنت 📦`, 'warning');

      const offlineId = this.selectedProduct.id || Date.now();
      const fullProd = { ...normalizedProd, id: offlineId };

      const idx = window.app.products.findIndex(p => (this.selectedProduct.id && p.id === this.selectedProduct.id) || (barcode && p.barcode === barcode));
      if (idx > -1) {
        window.app.products[idx] = { ...window.app.products[idx], ...fullProd };
      } else {
        window.app.products.unshift(fullProd);
      }

      localStorage.setItem('syrian_home_products', JSON.stringify(window.app.products));
      window.categoryController?.registerCategoryIfNew(category, subCategory);
      window.app?.extractTaxonomy();
      window.app?.renderCategories();
      window.app?.renderProducts();

      document.getElementById('inv-product-edit-form')?.classList.add('hidden');
      if (document.getElementById('inv-search-input')) {
        document.getElementById('inv-search-input').value = '';
      }
    }
  }
}

window.inventoryController = new InventoryController();
