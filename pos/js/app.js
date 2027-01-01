const DEFAULT_PRODUCTS = [];

class App {
  constructor() {
    let saved = [];
    try {
      saved = JSON.parse(localStorage.getItem('syrian_home_products') || '[]');
    } catch (e) {
      saved = [];
    }

    this.products = Array.isArray(saved) ? saved : [];
    if (window.syncManager) {
      this.products = this.products.map(p => window.syncManager.normalizeProduct(p));
    }
    this.categories = [];
    this.subCategoriesMap = {};
    this.activeCategory = 'all';
    this.activeSubCategory = 'all';
    this.currentView = 'pos'; // 'pos', 'orders', 'returns', 'reports', 'settings'
    this.theme = localStorage.getItem('pos_theme') || 'light';
    this.deliveryDrivers = [];
  }

  async init() {
    this.applyTheme(this.theme);
    this.bindEvents();
    // Render persistent cart items on startup
    window.cart?.render();

    // Init DreamSoft Desktop Mode & Live Clock (Desktop ONLY >= 1024px)
    if (window.innerWidth >= 1024) {
      const savedLayoutMode = localStorage.getItem('pos_desktop_layout_mode') || 'dreamsoft';
      this.applyPosLayoutMode(savedLayoutMode);
      this.startDsClock();
    } else {
      const dsPos = document.getElementById('view-pos-dreamsoft');
      if (dsPos) {
        dsPos.classList.add('hidden');
        dsPos.style.display = 'none';
      }
      const classicPos = document.getElementById('view-pos');
      if (classicPos) {
        classicPos.classList.remove('hidden', 'lg:hidden');
        classicPos.style.display = '';
      }
    }

    // Render initial products from local cache immediately (instant startup)
    if (this.products.length > 0) {
      if (window.syncManager) {
        this.products = this.products.map(p => window.syncManager.normalizeProduct(p));
      }
      this.extractCategories();
      this.renderCategories();
      this.renderProducts();
      this.renderDsFastItems();
    } else {
      this.renderProducts();
    }

    // Fetch fresh products from API in background and sync
    await this.fetchProducts();

    // Sync completed orders from cloud for multi-device harmony
    window.cart?.syncCompletedOrdersFromCloud();

    // Init Sync Manager status
    window.syncManager?.updateStatusBadge();

    // Health check ping
    this.checkServerHealth();

    // Defer non-critical controllers until tab activation or idle time (Ultra-Fast Startup)
    if ('requestIdleCallback' in window) {
      window.requestIdleCallback(() => {
        window.expensesController?.init();
      });
    }

    // Init Store Brand Name from Settings
    if (window.settingsController) {
      const store = window.settingsController.getStoreInfo();
      const brand = document.getElementById('brand-store-name');
      if (brand && store && store.store_name) {
        brand.textContent = store.store_name;
      }
    }

    // Render Lucide icons
    if (window.lucide) window.lucide.createIcons();
  }

  applyTheme(theme) {
    this.theme = theme;
    localStorage.setItem('pos_theme', theme);
    if (theme === 'dark') {
      document.documentElement.classList.add('dark');
    } else {
      document.documentElement.classList.remove('dark');
    }
  }

  toggleTheme() {
    this.applyTheme(this.theme === 'dark' ? 'light' : 'dark');
  }

  async checkServerHealth() {
    const badge = document.getElementById('server-status-badge');
    try {
      const res = await window.api.ping();
      if (badge) {
        if (res && (res.status === 'online' || res.status === 'ok' || res.success !== false)) {
          badge.innerHTML = `<span class="w-2.5 h-2.5 rounded-full bg-emerald-500 shadow-xs shadow-emerald-500/50 animate-pulse"></span>`;
          badge.title = 'متصل بالسيرفر (Online)';
          badge.className = 'inline-flex items-center justify-center w-5 h-5 rounded-full bg-emerald-500/15 border border-emerald-500/30 shrink-0';
        } else {
          badge.innerHTML = `<span class="w-2.5 h-2.5 rounded-full bg-rose-500"></span>`;
          badge.title = 'غير متصل بالسيرفر (Offline)';
          badge.className = 'inline-flex items-center justify-center w-5 h-5 rounded-full bg-rose-500/15 border border-rose-500/30 shrink-0';
        }
      }
    } catch (e) {
      if (badge) {
        badge.innerHTML = `<span class="w-2.5 h-2.5 rounded-full bg-rose-500"></span>`;
        badge.title = 'غير متصل بالسيرفر (Offline)';
        badge.className = 'inline-flex items-center justify-center w-5 h-5 rounded-full bg-rose-500/15 border border-rose-500/30 shrink-0';
      }
    }
  }

  /* ==================== PRODUCT CATALOG & CATEGORIES ==================== */
  async fetchProducts(isManual = false) {
    const hasCached = this.products && this.products.length > 0;
    try {
      if (isManual || !hasCached) {
        this.showLoading(true, isManual ? 'جاري سحب وتحديث الأصناف من السيرفر...' : 'جاري تحميل الأصناف والأسعار...');
      }
      const res = await window.api.getProducts();
      if (isManual || !hasCached) {
        this.showLoading(false);
      }

      if (res && res.success && Array.isArray(res.products)) {
        this.products = res.products.map(p => window.syncManager ? window.syncManager.normalizeProduct(p) : p);
        localStorage.setItem('syrian_home_products', JSON.stringify(this.products));
        this.extractCategories();
        this.renderCategories();
        this.renderProducts();
        if (isManual) {
          this.showToast(`تمت المزامنة بنجاح: عدد الأصناف (${this.products.length}) ✅`, 'success');
        }
      } else {
        this.extractCategories();
        this.renderCategories();
        this.renderProducts();
      }
    } catch (err) {
      this.showLoading(false);
      // Seamless offline fallback
      if (this.products.length > 0) {
        this.products = this.products.map(p => window.syncManager ? window.syncManager.normalizeProduct(p) : p);
      }
      this.extractCategories();
      this.renderCategories();
      this.renderProducts();
      this.renderDsFastItems();
      if (isManual) {
        this.showToast('تعذر الاتصال بالسيرفر للمزامنة - تم الإبقاء على البيانات المحلية', 'warning');
      }
    }
  }

  async refreshProductsQuietly() {
    try {
      const res = await window.api.getProducts();
      if (res && res.success && Array.isArray(res.products)) {
        this.products = res.products.map(p => window.syncManager ? window.syncManager.normalizeProduct(p) : p);
        localStorage.setItem('syrian_home_products', JSON.stringify(this.products));
        this.extractCategories();
        this.renderCategories();
        this.renderProducts();
      }
    } catch (e) {}
  }

  extractCategories() {
    const set = new Set();
    const subMap = {};

    // 1. Pull from CategoryController if available
    let validTaxonomy = null;
    if (window.categoryController) {
      validTaxonomy = window.categoryController.getTaxonomy();
      for (const [main, subs] of Object.entries(validTaxonomy)) {
        set.add(main);
        if (!subMap[main]) subMap[main] = new Set();
        subs.forEach(s => subMap[main].add(s));
      }
    }

    // 2. Also ensure all product categories are covered, sanitizing deleted ones
    this.products.forEach(p => {
      let cat = (p.category && p.category.trim()) || 'عام';
      const sub = (p.sub_category || p.subcategory || '').trim();

      // If category was deleted from taxonomy, sanitize product category to 'عام'
      if (validTaxonomy && Object.keys(validTaxonomy).length > 0 && !validTaxonomy[cat] && cat !== 'عام') {
        p.category = 'عام';
        p.sub_category = '';
        p.subcategory = '';
        cat = 'عام';
      }

      set.add(cat);
      if (!subMap[cat]) subMap[cat] = new Set();
      if (sub) subMap[cat].add(sub);
    });

    this.categories = Array.from(set).sort((a, b) => {
      if (a === 'عام') return 1;
      if (b === 'عام') return -1;
      return a.localeCompare(b, 'ar');
    });
    this.subCategoriesMap = subMap;
  }

  extractTaxonomy() {
    this.extractCategories();
  }

  renderCategories() {
    const container = document.getElementById('categories-bar');
    const subContainer = document.getElementById('subcategories-bar');
    if (!container) return;

    // 1. Main Categories Bar
    let html = `
      <button onclick="window.app.filterByCategory('all')" class="category-btn px-4 py-2 rounded-2xl text-xs font-bold whitespace-nowrap transition-all border ${this.activeCategory === 'all' ? 'bg-indigo-600 text-white border-indigo-600 shadow-sm' : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border-gray-200 dark:border-gray-700 hover:border-indigo-300'}">
        جميع الأصناف (${this.products.length})
      </button>
    `;

    const escAttr = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    this.categories.forEach(cat => {
      const count = this.products.filter(p => (p.category || 'عام') === cat).length;
      const isSelected = this.activeCategory === cat;
      html += `
        <button type="button" data-cat="${escAttr(cat)}" onclick="window.app.filterByCategory(this.getAttribute('data-cat'))" class="category-btn px-4 py-2 rounded-2xl text-xs font-bold whitespace-nowrap transition-all border ${isSelected ? 'bg-indigo-600 text-white border-indigo-600 shadow-sm' : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border-gray-200 dark:border-gray-700 hover:border-indigo-300'}">
          ${escAttr(cat)} (${count})
        </button>
      `;
    });

    // Action buttons on categories bar (Always clearly visible on PC & Mobile)
    html += `
      <div class="flex items-center gap-1.5 shrink-0 me-1">
        <button onclick="window.categoryController?.openCategoryManagerModal()" class="px-3 py-2 rounded-2xl text-xs font-bold whitespace-nowrap transition-all border border-dashed border-indigo-400 dark:border-indigo-600 bg-indigo-50 hover:bg-indigo-100 dark:bg-indigo-950/60 dark:hover:bg-indigo-900/80 text-indigo-700 dark:text-indigo-300 flex items-center gap-1 cursor-pointer shadow-2xs" title="إضافة وتعديل الأقسام والتصنيفات">
          <span>➕ إضافة تصنيف</span>
        </button>
    `;

    if (this.activeCategory && this.activeCategory !== 'all') {
      html += `
        <button type="button" data-cat="${escAttr(this.activeCategory)}" onclick="window.categoryController?.editCategory(this.getAttribute('data-cat'))" class="px-2.5 py-2 rounded-2xl text-xs font-bold whitespace-nowrap transition-all border border-blue-300 dark:border-blue-700 bg-blue-50 hover:bg-blue-100 dark:bg-blue-950/60 text-blue-700 dark:text-blue-300 flex items-center gap-1 cursor-pointer shadow-2xs" title="تعديل وتغيير اسم هذا القسم الرئيسي">
          <i data-lucide="edit-3" class="w-3.5 h-3.5"></i>
          <span>✏️ تعديل (${escAttr(this.activeCategory)})</span>
        </button>
      `;
    }

    html += `
        <button onclick="window.app.switchView('categories')" class="px-2.5 py-2 rounded-2xl text-xs font-bold whitespace-nowrap transition-all border border-gray-300 dark:border-gray-600 bg-gray-100 hover:bg-gray-200 dark:bg-gray-700 text-gray-700 dark:text-gray-200 flex items-center gap-1 cursor-pointer" title="فتح شاشة إدارة شجرة الأقسام والتصنيفات الكاملة">
          <span>📁 كل الأقسام</span>
        </button>
      </div>
    `;

    container.innerHTML = html;

    // 2. Sub Categories Bar (if active category has subcategories)
    if (subContainer) {
      if (this.activeCategory !== 'all' && this.subCategoriesMap[this.activeCategory] && this.subCategoriesMap[this.activeCategory].size > 0) {
        const subs = Array.from(this.subCategoriesMap[this.activeCategory]);
        let subHtml = `
          <div class="flex items-center gap-1.5 overflow-x-auto no-scrollbar py-1 text-xs">
            <span class="text-[11px] font-bold text-gray-400 shrink-0">القسم الفرعي:</span>
            <button onclick="window.app.filterBySubCategory('all')" class="px-3 py-1 rounded-xl text-[11px] font-bold whitespace-nowrap transition-all border ${this.activeSubCategory === 'all' ? 'bg-indigo-50 dark:bg-indigo-950 text-indigo-700 dark:text-indigo-300 border-indigo-300 dark:border-indigo-700' : 'bg-white dark:bg-gray-800 text-gray-600 dark:text-gray-400 border-gray-200 dark:border-gray-700 hover:bg-gray-50'}">
              الكل
            </button>
        `;

        subs.forEach(sub => {
          const isSubSelected = this.activeSubCategory === sub;
          subHtml += `
            <button type="button" data-sub="${escAttr(sub)}" onclick="window.app.filterBySubCategory(this.getAttribute('data-sub'))" class="px-3 py-1 rounded-xl text-[11px] font-bold whitespace-nowrap transition-all border ${isSubSelected ? 'bg-indigo-600 text-white border-indigo-600 shadow-2xs' : 'bg-white dark:bg-gray-800 text-gray-600 dark:text-gray-400 border-gray-200 dark:border-gray-700 hover:bg-gray-50'}">
              ${escAttr(sub)}
            </button>
          `;
        });

        // Quick add subcategory or edit selected subcategory
        subHtml += `
          <button type="button" data-cat="${escAttr(this.activeCategory)}" onclick="window.categoryController?.openCategoryManagerModal(this.getAttribute('data-cat'), true)" class="px-2.5 py-1 rounded-xl text-[11px] font-bold whitespace-nowrap transition-all border border-dashed border-emerald-300 dark:border-emerald-700 bg-emerald-50 hover:bg-emerald-100 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300 flex items-center gap-1 cursor-pointer" title="إضافة قسم فرعي جديد">
            <span>➕ فرعي جديد</span>
          </button>
        `;

        if (this.activeSubCategory && this.activeSubCategory !== 'all') {
          subHtml += `
            <button type="button" data-cat="${escAttr(this.activeCategory)}" data-sub="${escAttr(this.activeSubCategory)}" onclick="window.categoryController?.editCategory(this.getAttribute('data-cat'), this.getAttribute('data-sub'))" class="px-2.5 py-1 rounded-xl text-[11px] font-bold whitespace-nowrap transition-all border border-blue-300 dark:border-blue-700 bg-blue-50 hover:bg-blue-100 dark:bg-blue-950/60 text-blue-700 dark:text-blue-300 flex items-center gap-1 cursor-pointer" title="تعديل اسم الفرعي">
              <span>✏️ تعديل الفرعي</span>
            </button>
          `;
        }

        subHtml += `</div>`;
        subContainer.innerHTML = subHtml;
        subContainer.classList.remove('hidden');
      } else {
        subContainer.innerHTML = '';
        subContainer.classList.add('hidden');
      }
    }
  }

  filterByCategory(cat) {
    this.activeCategory = cat;
    this.activeSubCategory = 'all';
    this.renderCategories();
    this.renderProducts();
  }

  filterBySubCategory(sub) {
    this.activeSubCategory = sub;
    this.renderCategories();
    this.renderProducts();
  }

  renderProducts(searchQuery = '') {
    const grid = document.getElementById('products-grid');
    if (!grid) return;

    let filtered = [...this.products];

    // Filter by Main Category
    if (this.activeCategory !== 'all') {
      filtered = filtered.filter(p => (p.category || 'عام') === this.activeCategory);
    }

    // Filter by Sub Category
    if (this.activeSubCategory && this.activeSubCategory !== 'all') {
      filtered = filtered.filter(p => (p.sub_category || p.subcategory) === this.activeSubCategory);
    }

    // Filter by Search Query (Name, Barcode, Local Code, or Parsed Scale Code)
    const rawQ = (searchQuery || document.getElementById('product-search-input')?.value || '').trim();
    if (rawQ) {
      const q = rawQ.toLowerCase();
      const parsed = window.BarcodeParser ? window.BarcodeParser.parse(rawQ) : null;

      if (parsed && parsed.isScale) {
        filtered = filtered.filter(p => 
          window.BarcodeParser.matchesProduct(parsed, p) ||
          (p.name && p.name.toLowerCase().includes(q))
        );
      } else {
        filtered = filtered.filter(p => 
          (p.name && p.name.toLowerCase().includes(q)) ||
          (p.barcode && p.barcode.toLowerCase().includes(q)) ||
          (p.local_code && p.local_code.toLowerCase().includes(q)) ||
          (p.has_pack == 1 && ((p.pack_name && p.pack_name.toLowerCase().includes(q)) || (p.pack_barcode && p.pack_barcode.toLowerCase().includes(q)))) ||
          (String(p.id) === q)
        );
      }
    }

    if (this.products.length === 0) {
      grid.innerHTML = `
        <div class="col-span-full py-16 text-center text-gray-400">
          <i data-lucide="boxes" class="w-14 h-14 mx-auto mb-3 opacity-30 text-indigo-500"></i>
          <h4 class="text-sm font-bold text-gray-700 dark:text-gray-300">لا توجد أصناف في الكتالوج حالياً</h4>
          <p class="text-xs text-gray-400 mt-1">تمت مزامنة الكتالوج مع السيرفر بنجاح (0 صنف). يمكنك إضافة أصناف جديدة من شاشة الجرد.</p>
          <div class="flex items-center justify-center gap-2 mt-4">
            <button onclick="window.app.fetchProducts(true)" class="px-4 py-2 rounded-xl bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-300 font-bold text-xs hover:bg-gray-200 transition flex items-center gap-1.5">
              <i data-lucide="refresh-cw" class="w-3.5 h-3.5"></i>
              تحديث من السيرفر
            </button>
            <button onclick="window.inventoryController.openNewProductForm(); window.app.switchView('inventory');" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-md transition flex items-center gap-1.5">
              <i data-lucide="plus-circle" class="w-3.5 h-3.5"></i>
              + إضافة صنف جديد
            </button>
          </div>
        </div>
      `;
      if (window.lucide) window.lucide.createIcons({ root: grid });
      return;
    }

    if (filtered.length === 0) {
      grid.innerHTML = `
        <div class="col-span-full py-16 text-center text-gray-400">
          <i data-lucide="package-search" class="w-12 h-12 mx-auto mb-2 opacity-40"></i>
          <p class="text-xs font-semibold">لم يتم العثور على أي صنف مطابق للبحث</p>
        </div>
      `;
      if (window.lucide) window.lucide.createIcons({ root: grid });
      return;
    }

    const maxVisible = 48;
    if (this._lastSearchQuery !== rawQ || this._lastCategory !== this.activeCategory || this._lastSubCategory !== this.activeSubCategory) {
      this.productsPageLimit = maxVisible;
      this._lastSearchQuery = rawQ;
      this._lastCategory = this.activeCategory;
      this._lastSubCategory = this.activeSubCategory;
    }
    const currentLimit = this.productsPageLimit || maxVisible;
    const toRender = filtered.slice(0, currentLimit);

    grid.innerHTML = toRender.map(p => {
      const price = parseFloat(p.price || 0);
      const stock = parseFloat(p.stock || 0);
      const isWeight = p.unit_type === 'weight' || p.unit === 'كجم' || p.is_weight;
      const isLowStock = stock <= (isWeight ? 2 : 3);
      const hasPack = p.has_pack == 1 && parseFloat(p.pack_price || 0) > 0;

      return `
        <div onclick="window.app.onProductCardClick(${p.id})" class="product-card p-3 sm:p-3.5 bg-white dark:bg-gray-800 rounded-2xl border border-gray-200/90 dark:border-gray-700/80 shadow-xs hover:shadow-md hover:border-indigo-500/80 dark:hover:border-indigo-400 cursor-pointer flex flex-col justify-between gap-2 select-none relative group transition-all duration-150">
          
          <!-- Top Badges Row -->
          <div class="flex items-center justify-between gap-1 text-[10px]">
            <div class="flex items-center gap-1 flex-wrap">
              <button type="button"
                      data-unit-badge="${p.id}"
                      title="اضغط مطولاً للتعديل بين ميزان وقطعة"
                      onpointerdown="window.app.startUnitBadgeHold(event, ${p.id}, this)"
                      onpointerup="window.app.cancelUnitBadgeHold(this)"
                      onpointerleave="window.app.cancelUnitBadgeHold(this)"
                      onpointercancel="window.app.cancelUnitBadgeHold(this)"
                      oncontextmenu="event.preventDefault(); event.stopPropagation(); window.app.openQuickUnitModal(${p.id}); return false;"
                      onclick="window.app.onUnitBadgeClick(event, ${p.id})"
                      class="px-2 py-0.5 rounded-full font-bold border flex items-center gap-1 cursor-pointer select-none touch-none transition-transform duration-150 ${isWeight ? 'bg-[#FBF6EA] dark:bg-amber-950/70 text-[#8A6719] dark:text-amber-300 border-[#E6D9B8] dark:border-amber-800/60' : 'bg-[#F2EFEA] dark:bg-white/10 text-[#4A4240] dark:text-gray-200 border-[#E2DDD5] dark:border-white/15'}">
                <i data-lucide="${isWeight ? 'scale' : 'package'}" class="w-3 h-3 shrink-0"></i>
                <span>${isWeight ? 'ميزان' : 'قطعة'}</span>
              </button>
              ${hasPack ? `<span class="px-1.5 py-0.5 rounded-full bg-amber-100 dark:bg-amber-900/60 text-amber-800 dark:text-amber-300 font-bold text-[9px]">دستة</span>` : ''}
            </div>
            <span class="font-bold px-2 py-0.5 rounded-full font-mono ${isLowStock ? 'bg-rose-50 text-rose-600 dark:bg-rose-950 dark:text-rose-400 border border-rose-200 dark:border-rose-800' : 'bg-emerald-50 text-emerald-600 dark:bg-emerald-950 dark:text-emerald-400 border border-emerald-200 dark:border-emerald-800'}">
              ${isWeight ? parseFloat(stock).toFixed(2) + ' كجم' : stock + ' ق'}
            </span>
          </div>

          <!-- Title & Meta -->
          <div class="flex-1 flex flex-col justify-start my-0.5">
            <h4 class="text-xs sm:text-sm font-bold text-gray-900 dark:text-white leading-snug line-clamp-2 min-h-[2.4rem]">${p.name}</h4>
            ${p.local_code || p.sub_category ? `
              <p class="text-[10px] text-gray-400 mt-1 font-mono flex items-center gap-1.5 flex-wrap">
                ${p.sub_category ? `<span class="text-indigo-500 dark:text-indigo-400 font-sans font-medium">${p.sub_category}</span>` : ''}
                ${p.local_code ? `<span class="bg-gray-100 dark:bg-gray-700 px-1.5 py-0.5 rounded font-bold text-gray-500">${p.local_code}</span>` : ''}
              </p>
            ` : ''}
          </div>

          <!-- Pack Multi-Unit Quick Action -->
          ${hasPack ? `
            <div class="flex items-center justify-between bg-amber-50/90 dark:bg-amber-950/60 px-2 py-1.5 rounded-xl border border-amber-200 dark:border-amber-800/60 text-[11px]">
              <span class="font-bold text-amber-800 dark:text-amber-300 truncate max-w-[110px]" title="${p.pack_name || 'دستة/كرتونة'}">
                📦 ${p.pack_name || 'دستة'} (${p.pack_qty || 12})
              </span>
              <button type="button" onclick="window.app.addPackToCart(event, ${p.id})" class="px-2 py-0.5 rounded-lg bg-amber-500 hover:bg-amber-400 text-slate-950 font-black text-xs shadow-xs transition active:scale-95 shrink-0" title="إضافة دستة/كرتونة للسلة">
                ${parseFloat(p.pack_price || 0).toFixed(2)} ج.م +
              </button>
            </div>
          ` : ''}

          <!-- Price and Add Button -->
          <div class="flex items-center justify-between pt-2 border-t border-gray-100 dark:border-gray-700/60 mt-auto">
            <div class="flex flex-col">
              <span class="text-sm sm:text-base font-black text-indigo-600 dark:text-indigo-400 font-mono leading-tight">
                ${price.toFixed(2)} <span class="text-[10px] font-normal text-gray-500">ج.م</span>
              </span>
              <span class="text-[9px] text-gray-400 font-medium">
                ${isWeight ? 'لكل 1 كجم' : 'لكل قطعة'}
              </span>
            </div>
            <div class="w-7 h-7 rounded-xl bg-indigo-600 group-hover:bg-indigo-700 text-white flex items-center justify-center font-bold text-sm shadow-xs transition active:scale-95">
              +
            </div>
          </div>

        </div>
      `;
    }).join('') + (filtered.length > currentLimit ? `
      <div class="col-span-full py-4 text-center">
        <button type="button" onclick="window.app.loadMoreProducts()" class="px-6 py-2.5 rounded-2xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs shadow-md transition flex items-center justify-center gap-2 mx-auto cursor-pointer">
          <i data-lucide="arrow-down" class="w-4 h-4"></i>
          <span>عرض المزيد من الأصناف (متبقي ${filtered.length - currentLimit} صنف) ⚡</span>
        </button>
      </div>
    ` : '');

    if (window.lucide) window.lucide.createIcons({ root: grid });
  }

  loadMoreProducts() {
    this.productsPageLimit = (this.productsPageLimit || 48) + 48;
    this.renderProducts();
  }

  loadMoreDetailedProducts() {
    this._detailedPageLimit = (this._detailedPageLimit || 48) + 48;
    this.renderProductsWithList(this._detailedFilteredList || []);
  }

  onProductCardClick(productId) {
    if (this._suppressNextCardClick) {
      this._suppressNextCardClick = false;
      return;
    }
    const product = this.products.find(p => Number(p.id) === Number(productId));
    if (product) {
      const isWeight = product.unit_type === 'weight' || product.unit === 'كجم' || product.is_weight || product.is_weight_based == 1;
      if (isWeight) {
        this.openWeightModal(product, 0.250, false);
      } else {
        window.posScanner?.playSuccessBeep();
        window.cart?.addItem(product, 1);
      }
    }
  }

  /* ==================== LONG-PRESS QUICK UNIT EDIT (ميزان / قطعة) ==================== */
  startUnitBadgeHold(event, productId, el) {
    // Only trigger on primary mouse button or touch/pen
    if (event && event.pointerType === 'mouse' && event.button !== 0) return;
    if (event) event.stopPropagation();
    this.cancelUnitBadgeHold(el);
    this._unitHoldTriggered = false;
    if (el) {
      el.classList.add('scale-90', 'ring-2', 'ring-[#B92B2F]/50');
    }
    this._unitHoldEl = el;
    this._unitHoldTimer = setTimeout(() => {
      this._unitHoldTriggered = true;
      this._suppressNextCardClick = true;
      if (el) el.classList.remove('scale-90', 'ring-2', 'ring-[#B92B2F]/50');
      try { navigator.vibrate?.(35); } catch (e) {}
      this.openQuickUnitModal(productId);
    }, 480);
  }

  cancelUnitBadgeHold(el) {
    if (this._unitHoldTimer) {
      clearTimeout(this._unitHoldTimer);
      this._unitHoldTimer = null;
    }
    const target = el || this._unitHoldEl;
    if (target) target.classList.remove('scale-90', 'ring-2', 'ring-[#B92B2F]/50');
  }

  onUnitBadgeClick(event, productId) {
    if (this._unitHoldTriggered) {
      if (event) {
        event.preventDefault();
        event.stopPropagation();
      }
      this._unitHoldTriggered = false;
      setTimeout(() => { this._suppressNextCardClick = false; }, 120);
      return;
    }
    // Short tap adds to cart normally
    if (event) event.stopPropagation();
    this.onProductCardClick(productId);
  }

  openQuickUnitModal(productId) {
    const product = this.products.find(p => Number(p.id) === Number(productId));
    if (!product) return;
    const isWeight = product.unit_type === 'weight' || product.unit === 'كجم' || product.is_weight || product.is_weight_based == 1;
    this._quickUnitProduct = product;
    this._quickUnitSelected = isWeight ? 'weight' : 'piece';

    const modal = document.getElementById('quick-unit-edit-modal');
    const nameEl = document.getElementById('quick-unit-prod-name');
    const currentEl = document.getElementById('quick-unit-current-label');
    if (nameEl) nameEl.textContent = product.name;
    if (currentEl) currentEl.textContent = isWeight ? 'الوضع الحالي: ميزان (كيلو)' : 'الوضع الحالي: قطعة';

    this.selectQuickUnitOption(this._quickUnitSelected);
    if (modal) {
      modal.classList.remove('hidden');
      modal.classList.add('flex');
      if (window.lucide) window.lucide.createIcons({ root: modal });
    }
  }

  selectQuickUnitOption(unitType) {
    this._quickUnitSelected = unitType === 'weight' ? 'weight' : 'piece';
    const wBtn = document.getElementById('quick-unit-opt-weight');
    const pBtn = document.getElementById('quick-unit-opt-piece');
    const activeCls = ['bg-[#231F20]', 'text-white', 'border-[#231F20]', 'shadow-sm'];
    const idleCls = ['bg-[#F7F5F2]', 'text-[#231F20]', 'border-[#E2DDD5]', 'dark:bg-white/5', 'dark:text-gray-200', 'dark:border-white/15'];
    if (wBtn) {
      wBtn.classList.remove(...activeCls, ...idleCls);
      wBtn.classList.add(...(this._quickUnitSelected === 'weight' ? activeCls : idleCls));
    }
    if (pBtn) {
      pBtn.classList.remove(...activeCls, ...idleCls);
      pBtn.classList.add(...(this._quickUnitSelected === 'piece' ? activeCls : idleCls));
    }
  }

  closeQuickUnitModal() {
    const modal = document.getElementById('quick-unit-edit-modal');
    if (modal) {
      modal.classList.add('hidden');
      modal.classList.remove('flex');
    }
    this._quickUnitProduct = null;
  }

  async saveQuickUnit() {
    const product = this._quickUnitProduct;
    if (!product) return;
    const isWeight = this._quickUnitSelected === 'weight';
    const saveBtn = document.getElementById('quick-unit-save-btn');
    if (saveBtn) {
      saveBtn.disabled = true;
      saveBtn.dataset.orig = saveBtn.innerHTML;
      saveBtn.textContent = 'جاري الحفظ...';
    }

    try {
      const res = await window.api.updateProductUnit(product.id, isWeight);
      if (res && res.success) {
        const idx = this.products.findIndex(p => Number(p.id) === Number(product.id));
        if (idx >= 0) {
          this.products[idx] = {
            ...this.products[idx],
            is_weight_based: isWeight ? 1 : 0,
            is_weight: isWeight,
            unit_type: isWeight ? 'weight' : 'piece',
            unit: isWeight ? 'كجم' : 'قطعة',
            weight_unit: isWeight ? 'كيلو' : 'قطعة'
          };
          try { localStorage.setItem('syrian_home_products', JSON.stringify(this.products)); } catch (e) {}
        }
        if (Array.isArray(this._detailedFilteredList)) {
          const dIdx = this._detailedFilteredList.findIndex(p => Number(p.id) === Number(product.id));
          if (dIdx >= 0) {
            this._detailedFilteredList[dIdx] = {
              ...this._detailedFilteredList[dIdx],
              is_weight_based: isWeight ? 1 : 0,
              is_weight: isWeight,
              unit_type: isWeight ? 'weight' : 'piece',
              unit: isWeight ? 'كجم' : 'قطعة',
              weight_unit: isWeight ? 'كيلو' : 'قطعة'
            };
          }
          const advOpen = document.getElementById('advanced-search-panel') && !document.getElementById('advanced-search-panel').classList.contains('hidden');
          if (advOpen && this._detailedFilteredList.length) {
            this.renderProductsWithList(this._detailedFilteredList);
          } else {
            this.renderProducts();
          }
        } else {
          this.renderProducts();
        }
        this.closeQuickUnitModal();
        this.showToast(`تم تحويل "${product.name}" إلى ${isWeight ? 'ميزان (كيلو)' : 'قطعة'}`, 'success');
      } else {
        this.showToast(res?.error || 'تعذر حفظ التعديل، جرب مرة أخرى', 'error');
      }
    } catch (e) {
      this.showToast('تعذر الاتصال بالسيرفر لتحديث الصنف', 'error');
    } finally {
      if (saveBtn) {
        saveBtn.disabled = false;
        if (saveBtn.dataset.orig) saveBtn.innerHTML = saveBtn.dataset.orig;
      }
    }
  }

  addPackToCart(event, productId) {
    if (event) event.stopPropagation();
    const product = this.products.find(p => Number(p.id) === Number(productId));
    if (product) {
      window.posScanner?.playSuccessBeep();
      window.cart?.addPackItem(product, 1);
    }
  }

  /* ==================== SCALE / WEIGHT MODAL (الوزن بالجرام) ==================== */
  openWeightModal(product, currentQty = 0.250, isEditingExisting = false) {
    this.currentWeightProduct = product;
    this.isEditingWeightItem = isEditingExisting;
    const modal = document.getElementById('scale-weight-modal');
    if (!modal) return;

    document.getElementById('weight-modal-prod-name').textContent = product.name;
    document.getElementById('weight-modal-price-label').textContent = `السعر: ${parseFloat(product.price || 0).toFixed(2)} ج.م / كجم`;
    
    const input = document.getElementById('scale-weight-input');
    if (input) {
      const initialGrams = currentQty ? Math.round(currentQty * 1000) : 250;
      input.value = initialGrams;
    }
    this.onWeightInputChanged();

    modal.classList.remove('hidden');
    modal.style.display = 'flex';
    if (window.lucide) window.lucide.createIcons();

    setTimeout(() => {
      input?.focus();
      input?.select();
    }, 100);
  }

  closeWeightModal() {
    const modal = document.getElementById('scale-weight-modal');
    if (modal) {
      modal.classList.add('hidden');
      modal.style.display = 'none';
    }
    this.currentWeightProduct = null;
    this.isEditingWeightItem = false;
  }

  onWeightInputChanged() {
    if (!this.currentWeightProduct) return;
    const input = document.getElementById('scale-weight-input');
    const calcEl = document.getElementById('weight-modal-calc-total');
    const kgPreviewEl = document.getElementById('weight-modal-kg-preview');
    const grams = parseFloat(input?.value || 0);
    const weightKg = grams / 1000;
    const price = parseFloat(this.currentWeightProduct.price || 0);
    const total = weightKg * price;
    if (calcEl) calcEl.textContent = `${total.toFixed(2)} ج.م`;
    if (kgPreviewEl) kgPreviewEl.textContent = `${weightKg.toFixed(3)} كجم`;
  }

  setWeightPreset(grams) {
    const input = document.getElementById('scale-weight-input');
    if (input) {
      input.value = grams;
      this.onWeightInputChanged();
    }
  }

  confirmWeightAndAddToCart() {
    if (!this.currentWeightProduct) return;
    const input = document.getElementById('scale-weight-input');
    const grams = parseFloat(input?.value || 0);

    if (!grams || grams <= 0) {
      this.showToast('يرجى إدخال وزن صحيح بالجرام (أكبر من 0)', 'error');
      return;
    }

    const weightKg = parseFloat((grams / 1000).toFixed(4));
    window.posScanner?.playSuccessBeep();

    if (this.isEditingWeightItem) {
      window.cart?.updateQty(this.currentWeightProduct.id, weightKg);
    } else {
      window.cart?.addItem(this.currentWeightProduct, weightKg);
    }
    this.closeWeightModal();
  }

  openWeightModalForItem(productId) {
    const item = window.cart?.items?.find(i => i.product_id === productId);
    if (!item) return;
    const prod = this.products.find(p => p.id === productId) || item;
    this.openWeightModal(prod, item.qty, true);
  }

  quickSaveWithPrint() {
    if (window.cart?.editingOrderId) {
      window.cart.saveOrderEdits();
      return;
    }
    if (!window.cart || window.cart.items.length === 0) {
      this.showToast('سلة المشتريات فارغة!', 'warning');
      return;
    }
    const isDelivery = window.cart.orderType === 'delivery';
    const checkoutModal = document.getElementById('checkout-modal');
    const isCheckoutOpen = checkoutModal && !checkoutModal.classList.contains('hidden') && checkoutModal.style.display !== 'none';

    if (isDelivery && !isCheckoutOpen) {
      this.openCheckoutModal();
      this.showToast('يرجى تحديد الطيار وبيانات التوصيل ثم الضغط على F5 للحفظ والطباعة', 'info');
      return;
    }
    window.cart.checkout(true);
  }

  quickSaveWithoutPrint() {
    if (window.cart?.editingOrderId) {
      window.cart.saveOrderEdits();
      return;
    }
    if (!window.cart || window.cart.items.length === 0) {
      this.showToast('سلة المشتريات فارغة!', 'warning');
      return;
    }
    const isDelivery = window.cart.orderType === 'delivery';
    const checkoutModal = document.getElementById('checkout-modal');
    const isCheckoutOpen = checkoutModal && !checkoutModal.classList.contains('hidden') && checkoutModal.style.display !== 'none';

    if (isDelivery && !isCheckoutOpen) {
      this.openCheckoutModal();
      this.showToast('يرجى تحديد الطيار وبيانات التوصيل ثم الضغط على F4 للحفظ', 'info');
      return;
    }
    window.cart.checkout(false);
  }

  /* ==================== DETAILED SEARCH & PRICE FILTER (F7) ==================== */
  toggleAdvancedSearch(forceState = null) {
    const panel = document.getElementById('advanced-search-panel');
    if (!panel) return;
    const isCurrentlyHidden = panel.classList.contains('hidden');
    const shouldShow = forceState !== null ? forceState : isCurrentlyHidden;

    if (shouldShow) {
      panel.classList.remove('hidden');
      // Populate categories select
      const catSelect = document.getElementById('adv-category-select');
      if (catSelect) {
        const mains = window.categoryController ? window.categoryController.getAllMainCategories() : this.categories;
        const currentVal = catSelect.value;
        catSelect.innerHTML = `
          <option value="">-- كل التصنيفات --</option>
          ${mains.map(c => `<option value="${c}" ${c === currentVal ? 'selected' : ''}>${c}</option>`).join('')}
        `;
      }
      setTimeout(() => {
        document.getElementById('adv-price-min')?.focus();
      }, 50);
      this.showToast('شريط البحث التفصيلي وتصفية الأسعار 🔍 (F7)', 'info');
    } else {
      panel.classList.add('hidden');
    }
    if (window.lucide) window.lucide.createIcons();
  }

  applyDetailedSearch() {
    const minVal = parseFloat(document.getElementById('adv-price-min')?.value);
    const maxVal = parseFloat(document.getElementById('adv-price-max')?.value);
    const catVal = (document.getElementById('adv-category-select')?.value || '').trim();
    const query = (document.getElementById('product-search-input')?.value || '').trim().toLowerCase();

    const minPrice = !isNaN(minVal) ? minVal : null;
    const maxPrice = !isNaN(maxVal) ? maxVal : null;

    const filtered = this.products.filter(p => {
      // 1. Category Filter
      if (catVal && (p.category || 'عام') !== catVal) {
        return false;
      }
      // 2. Price Filter
      const price = parseFloat(p.price || 0);
      if (minPrice !== null && price < minPrice) {
        return false;
      }
      if (maxPrice !== null && price > maxPrice) {
        return false;
      }
      // 3. Text Search (Name, Barcode, Local Code, All Barcodes, SKU)
      if (query) {
        const name = (p.name || '').toLowerCase();
        const barcode = (p.barcode || '').toLowerCase();
        const localCode = (p.local_code || '').toLowerCase();
        const allBarcodes = (p.all_barcodes || '').toLowerCase();
        const sku = (p.sku || '').toLowerCase();
        if (!name.includes(query) && !barcode.includes(query) && !localCode.includes(query) && !allBarcodes.includes(query) && !sku.includes(query) && String(p.id) !== query) {
          return false;
        }
      }
      return true;
    });

    this._detailedFilteredList = filtered;
    this._detailedPageLimit = 48;
    this.renderProductsWithList(filtered);
  }

  resetDetailedSearch() {
    const minEl = document.getElementById('adv-price-min');
    const maxEl = document.getElementById('adv-price-max');
    const catEl = document.getElementById('adv-category-select');
    if (minEl) minEl.value = '';
    if (maxEl) maxEl.value = '';
    if (catEl) catEl.value = '';
    this.renderProducts();
    this.showToast('تمت إعادة ضبط فلاتر البحث التفصيلي', 'info');
  }

  renderProductsWithList(list) {
    const grid = document.getElementById('products-grid');
    if (!grid) return;
    if (list.length === 0) {
      grid.innerHTML = `
        <div class="col-span-full py-16 text-center text-gray-400">
          <i data-lucide="package-search" class="w-12 h-12 mx-auto mb-2 opacity-40 text-indigo-400"></i>
          <p class="text-sm font-bold text-gray-700 dark:text-gray-300">لا توجد منتجات مطابقة للبحث أو نطاق السعر المحدد</p>
          <button onclick="window.app.resetDetailedSearch()" class="mt-3 px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold shadow-xs hover:bg-indigo-700 transition">
            إلغاء الفلتر وعرض الكل
          </button>
        </div>
      `;
      if (window.lucide) window.lucide.createIcons();
      return;
    }

    const currentLimit = this._detailedPageLimit || 48;
    const toDisplay = list.slice(0, currentLimit);
    grid.innerHTML = toDisplay.map(p => {
      const price = parseFloat(p.price || 0);
      const stock = parseFloat(p.stock || 0);
      const isWeight = p.unit_type === 'weight' || p.unit === 'كجم' || p.is_weight;
      const isLowStock = stock <= (isWeight ? 2 : 3);

      return `
        <div onclick="window.app.onProductCardClick(${Number(p.id)})" 
             class="product-card group relative bg-white dark:bg-gray-800 rounded-2xl p-2.5 border border-gray-200/90 dark:border-gray-700/80 shadow-2xs hover:shadow-md hover:border-indigo-400 dark:hover:border-indigo-500 transition-all duration-150 flex flex-col justify-between cursor-pointer select-none active:scale-98">
          
          <div class="flex items-start justify-between gap-1.5 mb-1.5">
            <span class="px-2 py-0.5 rounded-lg text-[10px] font-bold ${isWeight ? 'bg-amber-100 dark:bg-amber-950 text-amber-700 dark:text-amber-300' : 'bg-indigo-50 dark:bg-indigo-950 text-indigo-600 dark:text-indigo-400'} truncate max-w-[110px]">
              ${p.category || 'عام'}
            </span>
            <span class="text-[10px] font-mono font-bold px-1.5 py-0.5 rounded-full ${isLowStock ? 'bg-rose-50 text-rose-600 dark:bg-rose-950 dark:text-rose-400 border border-rose-200 dark:border-rose-800' : 'bg-emerald-50 text-emerald-600 dark:bg-emerald-950 dark:text-emerald-400 border border-emerald-200 dark:border-emerald-800'}">
              ${isWeight ? parseFloat(stock).toFixed(2) + ' كجم' : stock + ' ق'}
            </span>
          </div>

          <h3 class="text-xs sm:text-sm font-bold text-gray-900 dark:text-white line-clamp-2 leading-tight mb-2 group-hover:text-indigo-600 dark:group-hover:text-indigo-400 transition-colors" title="${p.name}">
            ${p.name}
          </h3>

          <div class="pt-2 border-t border-gray-100 dark:border-gray-700/60 flex items-center justify-between mt-auto">
            <div class="flex flex-col">
              <span class="text-xs sm:text-sm font-black text-indigo-600 dark:text-indigo-400 font-mono">
                ${price.toFixed(2)} <span class="text-[10px] font-normal text-gray-500">ج.م</span>
              </span>
              <button type="button"
                      title="اضغط مطولاً للتعديل بين ميزان وقطعة"
                      onpointerdown="window.app.startUnitBadgeHold(event, ${Number(p.id)}, this)"
                      onpointerup="window.app.cancelUnitBadgeHold(this)"
                      onpointerleave="window.app.cancelUnitBadgeHold(this)"
                      onpointercancel="window.app.cancelUnitBadgeHold(this)"
                      oncontextmenu="event.preventDefault(); event.stopPropagation(); window.app.openQuickUnitModal(${Number(p.id)}); return false;"
                      onclick="window.app.onUnitBadgeClick(event, ${Number(p.id)})"
                      class="mt-0.5 self-start px-1.5 py-0.5 rounded-full text-[9px] font-bold border flex items-center gap-1 cursor-pointer select-none touch-none transition-transform duration-150 ${isWeight ? 'bg-[#FBF6EA] dark:bg-amber-950/70 text-[#8A6719] dark:text-amber-300 border-[#E6D9B8]' : 'bg-[#F2EFEA] dark:bg-white/10 text-[#6E6561] dark:text-gray-300 border-[#E2DDD5]'}">
                <i data-lucide="${isWeight ? 'scale' : 'package'}" class="w-2.5 h-2.5 shrink-0"></i>
                <span>${isWeight ? 'ميزان' : 'قطعة'}</span>
              </button>
            </div>

            <button type="button" class="w-7 h-7 rounded-xl bg-indigo-50 group-hover:bg-indigo-600 text-indigo-600 group-hover:text-white dark:bg-gray-700 dark:group-hover:bg-indigo-600 dark:text-gray-300 dark:group-hover:text-white flex items-center justify-center transition-all shadow-2xs pointer-events-none">
              <i data-lucide="plus" class="w-4 h-4"></i>
            </button>
          </div>

        </div>
      `;
    }).join('') + (list.length > currentLimit ? `
      <div class="col-span-full py-4 text-center">
        <button type="button" onclick="window.app.loadMoreDetailedProducts()" class="px-6 py-2.5 rounded-2xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs shadow-md transition flex items-center justify-center gap-2 mx-auto cursor-pointer">
          <i data-lucide="arrow-down" class="w-4 h-4"></i>
          <span>عرض المزيد (متبقي ${list.length - currentLimit} صنف)</span>
        </button>
      </div>
    ` : '');

    if (window.lucide) window.lucide.createIcons({ root: grid });
  }

  promptQuickDiscount() {
    if (!window.cart || window.cart.items.length === 0) {
      this.showToast('أضف أصنافاً أولاً لتطبيق الخصم', 'warning');
      return;
    }
    const current = window.cart.discountAmount || 0;
    const val = prompt('أدخل قيمة الخصم المباشر على الفاتورة بالجنيه (ج.م):', current > 0 ? current : '');
    if (val !== null) {
      const num = parseFloat(val) || 0;
      window.cart.setDiscount(num);
      this.showToast(num > 0 ? `تم تطبيق خصم بقيمة ${num.toFixed(2)} ج.م` : 'تم إلغاء الخصم', 'info');
    }
  }

  switchView(viewName) {
    this.currentView = viewName;

    // Update nav buttons
    document.querySelectorAll('.app-view-btn').forEach(btn => {
      const isTarget = btn.getAttribute('data-view') === viewName;
      if (isTarget) {
        btn.classList.add('bg-indigo-600', 'text-white', 'shadow-md');
        btn.classList.remove('text-gray-600', 'dark:text-gray-300');
      } else {
        btn.classList.remove('bg-indigo-600', 'text-white', 'shadow-md');
        btn.classList.add('text-gray-600', 'dark:text-gray-300');
      }
    });

    // Update Mobile Bottom Nav Tabs
    document.querySelectorAll('.mobile-tab-btn').forEach(btn => {
      const isTarget = btn.getAttribute('data-view') === viewName;
      if (isTarget) {
        btn.classList.add('text-indigo-600', 'dark:text-indigo-400', 'font-bold');
        btn.classList.remove('text-gray-400', 'dark:text-gray-500');
        const indicator = btn.querySelector('.tab-indicator');
        if (indicator) indicator.classList.remove('opacity-0');
      } else {
        btn.classList.remove('text-indigo-600', 'dark:text-indigo-400', 'font-bold');
        btn.classList.add('text-gray-400', 'dark:text-gray-500');
        const indicator = btn.querySelector('.tab-indicator');
        if (indicator) indicator.classList.add('opacity-0');
      }
    });

    // Update View Containers
    ['pos', 'orders', 'returns', 'inventory', 'categories', 'expenses', 'customers', 'employees', 'reports', 'settings'].forEach(v => {
      const el = document.getElementById(`view-${v}`);
      if (el) {
        if (v === viewName) {
          el.classList.remove('hidden');
          el.classList.add(v === 'pos' && window.innerWidth < 1024 ? 'grid' : 'flex');
        } else {
          el.classList.add('hidden');
          el.classList.remove('flex', 'grid');
        }
      }
    });

    // Mobile / Desktop POS View Routing
    const dsPosEl = document.getElementById('view-pos-dreamsoft');
    if (viewName === 'pos') {
      if (window.innerWidth >= 1024) {
        const savedMode = localStorage.getItem('pos_desktop_layout_mode') || 'dreamsoft';
        this.applyPosLayoutMode(savedMode);
      } else {
        if (dsPosEl) {
          dsPosEl.classList.add('hidden');
          dsPosEl.style.display = 'none';
        }
        const classicPos = document.getElementById('view-pos');
        if (classicPos) {
          classicPos.classList.remove('hidden', 'lg:hidden');
          classicPos.style.display = '';
        }
      }
    } else {
      if (dsPosEl) {
        dsPosEl.classList.add('hidden');
        dsPosEl.style.display = 'none';
      }
    }

    if (viewName === 'orders') {
      const isSettlement = document.getElementById('hub-panel-settlement')?.classList.contains('hidden') === false;
      if (isSettlement) {
        window.deliverySettlementController?.init();
      } else {
        window.ordersController?.loadOrders('pending');
      }
    } else if (viewName === 'returns') {
      window.returnsController?.init();
      window.cart?.syncCompletedOrdersFromCloud().then(() => {
        window.returnsController?.renderRecentInvoicesList();
      });
    } else if (viewName === 'categories') {
      window.categoryController?.renderCategoryView();
    } else if (viewName === 'reports') {
      window.reportsController?.loadReports('today');
    } else if (viewName === 'expenses') {
      window.expensesController?.init();
    } else if (viewName === 'customers') {
      window.customersController?.init();
    } else if (viewName === 'employees') {
      window.employeesController?.init();
    } else if (viewName === 'settings') {
      window.settingsController?.initForm();
    }

    // Auto close mobile drawer menu if open
    this.closeDrawerMenu();

    if (window.lucide) window.lucide.createIcons();
  }

  switchDeliveryHubSubTab(tab = 'sales') {
    const btnSales = document.getElementById('hub-tab-sales');
    const btnOrders = document.getElementById('hub-tab-orders');
    const btnSettlement = document.getElementById('hub-tab-settlement');
    const panelSales = document.getElementById('hub-panel-sales');
    const panelOrders = document.getElementById('hub-panel-orders');
    const panelSettlement = document.getElementById('hub-panel-settlement');

    // Reset all tabs
    [btnSales, btnOrders, btnSettlement].forEach(btn => {
      btn?.classList.remove('bg-indigo-600', 'text-white', 'shadow-xs');
      btn?.classList.add('text-gray-600', 'dark:text-gray-300');
    });
    [panelSales, panelOrders, panelSettlement].forEach(p => p?.classList.add('hidden'));

    if (tab === 'sales') {
      btnSales?.classList.add('bg-indigo-600', 'text-white', 'shadow-xs');
      btnSales?.classList.remove('text-gray-600', 'dark:text-gray-300');
      panelSales?.classList.remove('hidden');
      window.ordersController?.loadSalesInvoices();
    } else if (tab === 'orders') {
      btnOrders?.classList.add('bg-indigo-600', 'text-white', 'shadow-xs');
      btnOrders?.classList.remove('text-gray-600', 'dark:text-gray-300');
      panelOrders?.classList.remove('hidden');
      window.ordersController?.loadOrders('pending');
    } else {
      btnSettlement?.classList.add('bg-indigo-600', 'text-white', 'shadow-xs');
      btnSettlement?.classList.remove('text-gray-600', 'dark:text-gray-300');
      panelSettlement?.classList.remove('hidden');
      window.deliverySettlementController?.init();
    }

    if (window.lucide) window.lucide.createIcons();
  }

  toggleMobileCart() {
    const drawer = document.getElementById('mobile-cart-drawer');
    if (!drawer) return;
    if (drawer.classList.contains('hidden') || drawer.style.display === 'none') {
      drawer.classList.remove('hidden');
      drawer.style.display = 'flex';
    } else {
      drawer.classList.add('hidden');
      drawer.style.display = 'none';
    }
    if (window.lucide) window.lucide.createIcons();
  }

  toggleDrawerMenu() {
    const now = Date.now();
    if (this._drawerToggleLock && (now - this._drawerToggleLock < 300)) return;
    this._drawerToggleLock = now;

    const drawer = document.getElementById('mobile-nav-drawer');
    if (!drawer) return;
    const isHidden = drawer.classList.contains('hidden') || drawer.style.display === 'none';
    if (isHidden) {
      this.openDrawerMenu();
    } else {
      this.closeDrawerMenu();
    }
  }

  openDrawerMenu() {
    this._drawerToggleLock = Date.now();
    const drawer = document.getElementById('mobile-nav-drawer');
    if (!drawer) return;
    drawer.classList.remove('hidden');
    drawer.style.display = 'flex';
    document.body.style.overflow = 'hidden';
    if (window.lucide) window.lucide.createIcons();
  }

  closeDrawerMenu() {
    this._drawerToggleLock = Date.now();
    const drawer = document.getElementById('mobile-nav-drawer');
    if (!drawer) return;
    drawer.classList.add('hidden');
    drawer.style.display = 'none';
    document.body.style.overflow = '';
  }

  openSuppliersReport() {
    this.switchView('expenses');
    window.expensesController?.setMode('suppliers_report');
    this.closeDrawerMenu();
  }

  openSupplierStatementView(supplierId = null) {
    this.switchView('expenses');
    window.expensesController?.openSupplierLedger(supplierId);
    this.closeDrawerMenu();
  }

  /* ==================== CHECKOUT & DELIVERY MODAL LOGIC ==================== */
  async openCheckoutModal() {
    if (window.cart?.editingOrderId) {
      window.cart.saveOrderEdits();
      return;
    }
    if (window.cart.items.length === 0) {
      this.showToast('سلة المشتريات فارغة!', 'error');
      return;
    }

    const modal = document.getElementById('checkout-modal');
    
    // Load delivery drivers from API
    this.loadDeliveryDrivers();

    // Populate delivery fields from cart state
    const custName = document.getElementById('checkout-delivery-customer-name');
    const custPhone = document.getElementById('checkout-delivery-customer-phone');
    const custAddr = document.getElementById('checkout-delivery-customer-address');
    const feeInp = document.getElementById('checkout-delivery-fee');

    if (custName) custName.value = (window.cart.customerName === 'عميل نقدي' || window.cart.customerName === 'عميل دليفري') ? '' : window.cart.customerName;
    if (custPhone) custPhone.value = window.cart.customerPhone || '';
    if (custAddr) custAddr.value = window.cart.customerAddress || '';
    if (feeInp) feeInp.value = window.cart.deliveryFee || 15;

    const banner = document.getElementById('checkout-customer-info-banner');
    if (banner) banner.classList.add('hidden');

    // Apply Order Type (default: hall or current)
    this.setOrderType(window.cart.orderType || 'hall');

    // Default payment method
    this.selectPaymentMethod(window.cart.paymentMethod || 'cash');

    modal?.classList.remove('hidden');
    if (window.lucide) window.lucide.createIcons();
  }

  closeCheckoutModal() {
    document.getElementById('checkout-modal')?.classList.add('hidden');
  }

  setOrderType(type) {
    window.cart.orderType = type;
    const btnHall = document.getElementById('btn-ordertype-hall');
    const btnDelivery = document.getElementById('btn-ordertype-delivery');
    const deliveryFields = document.getElementById('checkout-delivery-fields');
    const deliveryPayment = document.getElementById('checkout-delivery-payment');
    const inStorePayment = document.getElementById('checkout-instore-payment');

    if (type === 'delivery') {
      btnDelivery?.classList.add('bg-[#B92B2F]', 'text-white', 'shadow-sm');
      btnDelivery?.classList.remove('text-[#4A4240]', 'text-gray-600', 'dark:text-gray-200', 'dark:text-gray-300', 'hover:bg-black/5', 'dark:hover:bg-white/10');
      btnHall?.classList.remove('bg-[#B92B2F]', 'bg-indigo-600', 'text-white', 'shadow-sm', 'shadow-xs');
      btnHall?.classList.add('text-[#4A4240]', 'dark:text-gray-200', 'hover:bg-black/5', 'dark:hover:bg-white/10');

      deliveryFields?.classList.remove('hidden');
      deliveryPayment?.classList.remove('hidden');
      inStorePayment?.classList.add('hidden');

      if (!window.cart.deliveryPerson || window.cart.deliveryPerson.trim() === '') {
        window.cart.deliveryPerson = 'ديلفري غير معروف';
      }
      const driverSelect = document.getElementById('checkout-delivery-driver-select');
      if (driverSelect && (!driverSelect.value || driverSelect.value === '')) {
        driverSelect.value = window.cart.deliveryPerson;
      }

      if (!window.cart.deliveryFee) {
        window.cart.deliveryFee = 15;
        const feeInp = document.getElementById('checkout-delivery-fee');
        if (feeInp) feeInp.value = 15;
      }
      this.updateDeliveryPaymentUI();
    } else {
      btnHall?.classList.add('bg-[#B92B2F]', 'text-white', 'shadow-sm');
      btnHall?.classList.remove('text-[#4A4240]', 'text-gray-600', 'dark:text-gray-200', 'dark:text-gray-300', 'hover:bg-black/5', 'dark:hover:bg-white/10');
      btnDelivery?.classList.remove('bg-[#B92B2F]', 'bg-indigo-600', 'text-white', 'shadow-sm', 'shadow-xs');
      btnDelivery?.classList.add('text-[#4A4240]', 'dark:text-gray-200', 'hover:bg-black/5', 'dark:hover:bg-white/10');

      deliveryFields?.classList.add('hidden');
      deliveryPayment?.classList.add('hidden');
      inStorePayment?.classList.remove('hidden');

      this.selectPaymentMethod(window.cart.paymentMethod || 'cash');
    }

    this.updateCheckoutTotals();
    if (window.lucide) window.lucide.createIcons();
  }

  setDeliveryPayMode(mode) {
    window.cart.deliveryPayMode = mode;
    if (mode === 'cod') {
      window.cart.paymentFeeVal = 0;
    } else {
      const fee = window.settingsController?.getPaymentMethodFee(window.cart.deliveryPrepaidMethod || 'instapay') || { type: 'percent', val: 0 };
      window.cart.paymentFeeType = fee.type;
      window.cart.paymentFeeVal = fee.val;
    }
    this.updatePaymentFeeUI();
    this.updateDeliveryPaymentUI();
    this.updateCheckoutTotals();
  }

  setDeliveryPrepaidMethod(method) {
    window.cart.deliveryPrepaidMethod = method;
    const methods = ['instapay', 'vodafone_cash', 'card', 'cash_store'];
    const ids = {
      instapay: 'btn-prepaid-instapay',
      vodafone_cash: 'btn-prepaid-vodafone',
      card: 'btn-prepaid-card',
      cash_store: 'btn-prepaid-cash'
    };

    methods.forEach(m => {
      const el = document.getElementById(ids[m]);
      if (m === method) {
        el?.classList.add('bg-[#B92B2F]', 'text-white', 'shadow-sm');
        el?.classList.remove('bg-white', 'dark:bg-gray-800', 'text-gray-700', 'dark:text-gray-300', 'border', 'bg-indigo-600');
      } else {
        el?.classList.remove('bg-[#B92B2F]', 'bg-indigo-600', 'text-white', 'shadow-sm', 'shadow-xs');
        el?.classList.add('bg-white', 'dark:bg-gray-800', 'border', 'border-gray-200', 'dark:border-gray-600', 'text-gray-700', 'dark:text-gray-300');
      }
    });

    if (method === 'cash_store') {
      window.cart.paymentFeeVal = 0;
    } else {
      const fee = window.settingsController?.getPaymentMethodFee(method) || { type: 'percent', val: 0 };
      window.cart.paymentFeeType = fee.type;
      window.cart.paymentFeeVal = fee.val;
    }

    this.updatePaymentFeeUI();
    this.updateCheckoutTotals();
  }

  onDeliveryPrepaidRefInput(val) {
    window.cart.deliveryPrepaidRef = val;
  }

  onDeliveryFeeChanged(val) {
    window.cart.deliveryFee = parseFloat(val || 0);
    this.updateCheckoutTotals();
  }

  setDeliveryFeePreset(val) {
    window.cart.deliveryFee = parseFloat(val || 0);
    const feeInp = document.getElementById('checkout-delivery-fee');
    if (feeInp) feeInp.value = val;
    this.updateCheckoutTotals();
  }

  updateCheckoutTotals() {
    const total = window.cart.getTotal();
    const modalTotal = document.getElementById('checkout-modal-total');
    if (modalTotal) modalTotal.textContent = `${total.toFixed(2)} ج.م`;

    if (window.cart.orderType === 'delivery') {
      this.updateDeliveryPaymentUI();
    } else {
      const cashInput = document.getElementById('checkout-cash-input');
      if (cashInput && window.cart.paymentMethod === 'cash') {
        cashInput.value = total.toFixed(2);
        window.cart.paidAmount = total;
      }
      this.updateChangeCalculation();
    }
  }

  selectPaymentMethod(method) {
    window.cart.paymentMethod = method;

    const cashFields = document.getElementById('checkout-cash-fields');
    const instapayFields = document.getElementById('checkout-instapay-fields');
    const vodafoneFields = document.getElementById('checkout-vodafone-fields');

    document.querySelectorAll('.pay-method-btn').forEach(btn => {
      if (btn.getAttribute('data-method') === method) {
        btn.className = 'pay-method-btn flex-1 py-3 px-1.5 rounded-xl text-xs font-bold bg-[#B92B2F] text-white shadow-sm flex flex-col items-center justify-center gap-1 cursor-pointer';
      } else {
        btn.className = 'pay-method-btn flex-1 py-3 px-1.5 rounded-xl text-xs font-bold bg-[#F2EFEA] dark:bg-white/10 text-[#4A4240] dark:text-gray-200 flex flex-col items-center justify-center gap-1 cursor-pointer hover:bg-[#E2DDD5] dark:hover:bg-white/15';
      }
    });

    if (method === 'cash') {
      cashFields?.classList.remove('hidden');
      instapayFields?.classList.add('hidden');
      vodafoneFields?.classList.add('hidden');
      window.cart.paymentFeeVal = 0;
    } else if (method === 'instapay') {
      cashFields?.classList.add('hidden');
      instapayFields?.classList.remove('hidden');
      vodafoneFields?.classList.add('hidden');
      const fee = window.settingsController?.getPaymentMethodFee('instapay') || { type: 'percent', val: 0 };
      window.cart.paymentFeeType = fee.type;
      window.cart.paymentFeeVal = fee.val;
    } else if (method === 'vodafone_cash') {
      cashFields?.classList.add('hidden');
      instapayFields?.classList.add('hidden');
      vodafoneFields?.classList.remove('hidden');
      const fee = window.settingsController?.getPaymentMethodFee('vodafone_cash') || { type: 'percent', val: 0 };
      window.cart.paymentFeeType = fee.type;
      window.cart.paymentFeeVal = fee.val;
    } else if (method === 'card') {
      cashFields?.classList.add('hidden');
      instapayFields?.classList.add('hidden');
      vodafoneFields?.classList.add('hidden');
      const fee = window.settingsController?.getPaymentMethodFee('card') || { type: 'percent', val: 0 };
      window.cart.paymentFeeType = fee.type;
      window.cart.paymentFeeVal = fee.val;
    }

    this.updatePaymentFeeUI();
    this.updateCheckoutTotals();
  }

  updatePaymentFeeUI(syncInput = true) {
    const feeSection = document.getElementById('checkout-payment-fee-section');
    if (!feeSection) return;

    const isDelivery = window.cart.orderType === 'delivery';
    const pm = isDelivery
      ? (window.cart.deliveryPayMode === 'prepaid' ? window.cart.deliveryPrepaidMethod : 'cash')
      : window.cart.paymentMethod;

    if (pm === 'cash' || pm === 'cash_store' || (isDelivery && window.cart.deliveryPayMode === 'cod')) {
      feeSection.classList.add('hidden');
      return;
    }

    feeSection.classList.remove('hidden');

    const methodLabel = pm === 'instapay' ? 'إنستاباي' :
                        pm === 'vodafone_cash' ? 'فودافون كاش' :
                        pm === 'card' ? 'فيزا / بطاقة' : 'الدفع الإلكتروني';

    const titleEl = document.getElementById('checkout-payment-fee-title');
    if (titleEl) titleEl.textContent = `ضريبة / رسوم إضافية على (${methodLabel}):`;

    const typeBtn = document.getElementById('checkout-payment-fee-type-btn');
    if (typeBtn) {
      typeBtn.textContent = window.cart.paymentFeeType === 'percent' ? '% نسبة مئوية' : 'ج.م مبلغ ثابت';
    }

    if (syncInput) {
      const inputEl = document.getElementById('checkout-payment-fee-input');
      if (inputEl) inputEl.value = window.cart.paymentFeeVal || 0;
    }

    const calculatedFee = window.cart.getPaymentFee();
    const previewEl = document.getElementById('checkout-payment-fee-preview');
    if (previewEl) {
      previewEl.textContent = `+${calculatedFee.toFixed(2)} ج.م`;
    }
  }

  onPaymentFeeValChanged(val) {
    window.cart.paymentFeeVal = Math.max(0, parseFloat(val || 0));
    this.updatePaymentFeeUI(false);
    this.updateCheckoutTotals();
  }

  togglePaymentFeeType() {
    window.cart.paymentFeeType = window.cart.paymentFeeType === 'percent' ? 'fixed' : 'percent';
    this.updatePaymentFeeUI(true);
    this.updateCheckoutTotals();
  }

  setPaymentFeePreset(val, type = 'percent') {
    window.cart.paymentFeeType = type;
    window.cart.paymentFeeVal = val;
    this.updatePaymentFeeUI(true);
    this.updateCheckoutTotals();
  }

  /* ==================== DELIVERY DRIVERS MANAGEMENT ==================== */
  async loadDeliveryDrivers() {
    try {
      const res = await window.api.getDeliveryDrivers();
      if (res && res.success && Array.isArray(res.drivers)) {
        this.deliveryDrivers = res.drivers;
        this.renderDeliveryDriversDropdown();
      }
    } catch (e) {
      console.warn('Error loading delivery drivers:', e);
    }
  }

  renderDeliveryDriversDropdown() {
    const select = document.getElementById('checkout-delivery-driver-select');
    if (!select) return;

    let html = '<option value="ديلفري غير معروف">🛵 ديلفري غير معروف (إسناد لاحقاً)</option>';
    this.deliveryDrivers.forEach(d => {
      const bal = parseFloat(d.cash_balance || 0);
      const isSelected = window.cart.deliveryPerson === d.name ? 'selected' : '';
      html += `<option value="${d.name}" ${isSelected} data-id="${d.id}" data-phone="${d.phone || ''}">
        🛵 ${d.name} ${d.phone ? `(${d.phone})` : ''} ${bal > 0 ? `• عهدة: ${bal.toFixed(2)} ج.م` : ''}
      </option>`;
    });
    select.innerHTML = html;
    if (window.cart.deliveryPerson && window.cart.deliveryPerson !== '') {
      select.value = window.cart.deliveryPerson;
    } else {
      select.value = 'ديلفري غير معروف';
      window.cart.deliveryPerson = 'ديلفري غير معروف';
    }
  }

  openNewDriverModal() {
    const modal = document.getElementById('new-driver-modal');
    if (modal) {
      modal.classList.remove('hidden');
      modal.style.display = 'flex';
      const n = document.getElementById('new-driver-name');
      const p = document.getElementById('new-driver-phone');
      const pin = document.getElementById('new-driver-pin');
      if (n) n.value = '';
      if (p) p.value = '';
      if (pin) pin.value = '1234';
      setTimeout(() => n?.focus(), 50);
      if (window.lucide) window.lucide.createIcons();
    }
  }

  closeNewDriverModal() {
    const modal = document.getElementById('new-driver-modal');
    if (modal) {
      modal.classList.add('hidden');
      modal.style.display = 'none';
      const n = document.getElementById('new-driver-name');
      const p = document.getElementById('new-driver-phone');
      const pin = document.getElementById('new-driver-pin');
      if (n) n.value = '';
      if (p) p.value = '';
      if (pin) pin.value = '1234';
    }
  }

  async saveNewDriver() {
    const name = (document.getElementById('new-driver-name')?.value || '').trim();
    const phone = (document.getElementById('new-driver-phone')?.value || '').trim();
    const pin = (document.getElementById('new-driver-pin')?.value || '1234').trim();

    if (!name) {
      this.showToast('يرجى كتابة اسم الطيار!', 'error');
      return;
    }

    try {
      this.showLoading(true, 'جاري حفظ بيانات الطيار...');
      const res = await window.api.syncDeliveryDriver({
        name: name,
        phone: phone,
        pin_code: pin,
        is_active: 1
      });
      this.showLoading(false);

      if (res && res.success) {
        this.showToast(`تمت إضافة الطيار (${name}) بنجاح!`, 'success');
        if (window.cart) {
          window.cart.deliveryPerson = name;
        }
        await this.loadDeliveryDrivers();
        if (window.employeesController) {
          window.employeesController.loadEmployees();
        }
        if (window.deliverySettlementController) {
          await window.deliverySettlementController.loadDrivers();
          window.deliverySettlementController.renderActiveTab();
          window.deliverySettlementController.renderKPIs();
        }
        this.closeNewDriverModal();
      } else {
        throw new Error(res.message || res.error || 'فشل حفظ الطيار');
      }
    } catch (e) {
      this.showLoading(false);
      this.showToast('خطأ: ' + e.message, 'error');
    }
  }

  updateChangeCalculation() {
    const input = document.getElementById('checkout-cash-input');
    const changeDisplay = document.getElementById('checkout-change-display');
    const paid = parseFloat(input?.value || 0);
    window.cart.paidAmount = paid;

    const change = window.cart.getChange();
    if (changeDisplay) {
      changeDisplay.textContent = `${change.toFixed(2)} ج.م`;
    }
  }

  quickCashAdd(amount) {
    const input = document.getElementById('checkout-cash-input');
    if (input) {
      let current = parseFloat(input.value || 0);
      input.value = (current + amount).toFixed(2);
      this.updateChangeCalculation();
    }
  }

  setExactCash() {
    const input = document.getElementById('checkout-cash-input');
    if (input) {
      input.value = window.cart.getTotal().toFixed(2);
      this.updateChangeCalculation();
    }
  }

  /* ==================== MOBILE CART DRAWER ==================== */
  toggleMobileCart() {
    const drawer = document.getElementById('mobile-cart-drawer');
    if (!drawer) return;
    if (drawer.classList.contains('hidden') || drawer.style.display === 'none') {
      drawer.classList.remove('hidden');
      drawer.style.display = 'flex';
    } else {
      drawer.classList.add('hidden');
      drawer.style.display = 'none';
    }
    if (window.lucide) window.lucide.createIcons();
  }

  /* ==================== EVENT BINDINGS ==================== */
  bindEvents() {
    // Search input (Debounced filter for typing + Instant Enter to add/scan)
    const searchInput = document.getElementById('product-search-input');
    let searchDebounceTimer = null;

    searchInput?.addEventListener('input', (e) => {
      clearTimeout(searchDebounceTimer);
      searchDebounceTimer = setTimeout(() => {
        this.renderProducts(e.target.value);
      }, 120);
    });

    searchInput?.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        clearTimeout(searchDebounceTimer);
        const val = (e.target.value || '').trim();
        if (val) {
          e.preventDefault();
          e.stopPropagation();
          if (window.posScanner) {
            window.posScanner.onDecodedText(val, 'search_input');
          } else {
            window.cart?.addProductByBarcode(val);
          }
          e.target.value = '';
          this.renderProducts('');
        }
      }
    });

    // DreamSoft Dedicated Direct Barcode Input
    const dsBarcodeInput = document.getElementById('ds-barcode-input');
    dsBarcodeInput?.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        const val = (e.target.value || '').trim();
        if (val) {
          e.preventDefault();
          e.stopPropagation();
          let qty = null;
          let code = val;
          if (val.includes('*')) {
            const parts = val.split('*');
            if (parts.length === 2 && !isNaN(parseFloat(parts[0]))) {
              qty = parseFloat(parts[0]);
              code = parts[1].trim();
            }
          }
          if (window.posScanner) {
            if (qty !== null) {
              const multInput = document.getElementById('ds-qty-multiplier');
              if (multInput) multInput.value = qty;
            }
            window.posScanner.onDecodedText(code, 'search_input');
          } else {
            window.cart?.addProductByBarcode(code, qty);
          }
          e.target.value = '';
          setTimeout(() => e.target.focus(), 60);
        }
      }
    });

    // Theme toggle
    document.getElementById('btn-theme-toggle')?.addEventListener('click', () => this.toggleTheme());

    // Navigation buttons
    document.querySelectorAll('.app-view-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        this.switchView(btn.getAttribute('data-view'));
      });
    });

    // Scanner modal buttons
    document.getElementById('btn-open-scanner')?.addEventListener('click', () => {
      window.posScanner?.openCameraModal();
    });
    document.getElementById('btn-close-scanner')?.addEventListener('click', () => {
      window.posScanner?.closeCameraModal();
    });

    // Checkout Modal buttons
    document.getElementById('btn-proceed-checkout')?.addEventListener('click', () => this.openCheckoutModal());
    document.getElementById('btn-mobile-checkout')?.addEventListener('click', () => {
      this.toggleMobileCart();
      this.openCheckoutModal();
    });
    document.getElementById('btn-close-checkout')?.addEventListener('click', () => this.closeCheckoutModal());
    document.getElementById('btn-submit-payment')?.addEventListener('click', () => window.cart?.checkout(true));
    document.getElementById('btn-submit-save-only')?.addEventListener('click', () => window.cart?.checkout(false));

    // Global Keyboard Shortcuts (F1..F12 DreamSoft POS Shortcuts)
    window.addEventListener('keydown', (e) => {
      // F1: شاشة البحث عن صنف (DreamSoft Item Search Lookup)
      if (e.key === 'F1' || e.keyCode === 112) {
        e.preventDefault();
        e.stopPropagation();
        this.openDsProductSearchModal();
        return;
      }

      // F2: New Sale / Clear cart
      if (e.key === 'F2' || e.keyCode === 113) {
        e.preventDefault();
        e.stopPropagation();
        window.cart?.newSale();
        document.getElementById('ds-barcode-input')?.focus();
        return;
      }

      // F3: Edit last item price/quantity
      if (e.key === 'F3' || e.keyCode === 114) {
        e.preventDefault();
        e.stopPropagation();
        window.cart?.editLastItemPrice();
        return;
      }

      // F4: Quick save WITHOUT printing
      if (e.key === 'F4' || e.keyCode === 115) {
        e.preventDefault();
        e.stopPropagation();
        this.quickSaveWithoutPrint();
        return;
      }

      // F5: Quick save WITH printing
      if (e.key === 'F5' || e.keyCode === 116) {
        e.preventDefault();
        e.stopPropagation();

        // If weight modal is open, confirm weight and add to cart
        const weightModal = document.getElementById('scale-weight-modal');
        if (weightModal && !weightModal.classList.contains('hidden') && weightModal.style.display !== 'none') {
          this.confirmWeightAndAddToCart();
          return;
        }

        // If receipt modal is open, dismiss and start new sale
        const receiptModal = document.getElementById('receipt-modal');
        if (receiptModal && !receiptModal.classList.contains('hidden') && receiptModal.style.display !== 'none') {
          receiptModal.classList.add('hidden');
          window.cart?.newSale();
          return;
        }

        this.quickSaveWithPrint();
        return;
      }

      // F6: Customer & Delivery Checkout
      if (e.key === 'F6' || e.keyCode === 117) {
        e.preventDefault();
        e.stopPropagation();
        this.openCheckoutModal();
        return;
      }

      // F7: حفظ مؤقت (Hold Temporary Invoice)
      if (e.key === 'F7' || e.keyCode === 118) {
        e.preventDefault();
        e.stopPropagation();
        window.cart?.holdCart();
        return;
      }

      // F8: استدعاء من حفظ مؤقت (Show Temporary Invoices Modal)
      if (e.key === 'F8' || e.keyCode === 119) {
        e.preventDefault();
        e.stopPropagation();
        window.cart?.showTempInvoicesModal();
        return;
      }

      // Delete: حذف صنف (Delete last item if not typing in input)
      if (e.key === 'Delete' || e.keyCode === 46) {
        const active = document.activeElement;
        const isInput = active && (active.tagName === 'INPUT' || active.tagName === 'TEXTAREA');
        if (!isInput) {
          e.preventDefault();
          e.stopPropagation();
          window.cart?.removeLastItem();
          return;
        }
      }

      // Home: للرجوع لكود الصنف (Focus barcode input)
      if (e.key === 'Home' || e.keyCode === 36) {
        const active = document.activeElement;
        if (!active || active.id !== 'ds-barcode-input') {
          e.preventDefault();
          e.stopPropagation();
          const barcodeInp = document.getElementById('ds-barcode-input') || document.getElementById('search-input');
          if (barcodeInp) {
            barcodeInp.focus();
            if (typeof barcodeInp.select === 'function') barcodeInp.select();
          }
          return;
        }
      }

      // F9: Show suspended / temporary invoices modal
      if (e.key === 'F9' || e.keyCode === 120) {
        e.preventDefault();
        e.stopPropagation();
        window.cart?.showTempInvoicesModal();
        return;
      }

      // F10: Toggle Fullscreen
      if (e.key === 'F10' || e.keyCode === 121) {
        e.preventDefault();
        e.stopPropagation();
        this.toggleFullscreen();
        return;
      }

      // F11: Invoice Discount
      if (e.key === 'F11' || e.keyCode === 122) {
        e.preventDefault();
        e.stopPropagation();
        this.promptQuickDiscount();
        return;
      }
    });


    // Window Resize Handler (Ensures clean separation of Mobile vs Desktop Layouts)
    window.addEventListener('resize', () => {
      if (this.currentView === 'pos') {
        if (window.innerWidth < 1024) {
          const dsView = document.getElementById('view-pos-dreamsoft');
          if (dsView) {
            dsView.classList.add('hidden');
            dsView.style.display = 'none';
          }
          const classicPos = document.getElementById('view-pos');
          if (classicPos) {
            classicPos.classList.remove('hidden', 'lg:hidden');
            classicPos.style.display = '';
          }
        } else {
          const savedMode = localStorage.getItem('pos_desktop_layout_mode') || 'dreamsoft';
          this.applyPosLayoutMode(savedMode);
        }
      }
    });

    // Receipt Modal Close & Print
    document.getElementById('btn-close-receipt')?.addEventListener('click', () => {
      document.getElementById('receipt-modal')?.classList.add('hidden');
    });
    // #btn-print-receipt already calls window.cart?.printViaCloudPrinter() via onclick cleanly.

    // Cash calculation listener
    document.getElementById('checkout-cash-input')?.addEventListener('input', () => this.updateChangeCalculation());

    // Return search
    document.getElementById('btn-search-return')?.addEventListener('click', () => {
      window.returnsController?.searchInvoice();
    });
    document.getElementById('return-search-input')?.addEventListener('keypress', (e) => {
      if (e.key === 'Enter') window.returnsController?.searchInvoice();
    });

    // Z-Report Print
    document.getElementById('btn-print-zreport')?.addEventListener('click', () => {
      window.reportsController?.printZReport();
    });
  }

  cleanText(text) {
    if (!text || typeof text !== 'string') return '';
    return text
      .replace(/âœ…/g, '✅')
      .replace(/âڑ،/g, '⚡')
      .replace(/âš ï¸ڈ/g, '⚠️')
      .replace(/âš /g, '⚠️')
      .replace(/âœ–/g, '✖')
      .replace(/âœ”/g, '✔')
      .replace(/âœ“/g, '✓')
      .replace(/â€¢/g, '•')
      .replace(/ï¸ڈ/g, '')
      .replace(/طھظ…طھ/g, 'تمت')
      .replace(/طھظ…/g, 'تم')
      .replace(/ط§ظ„ظ…ط²ط§ظ…ظ†ط©/g, 'المزامنة')
      .replace(/ط¨ظ†ط¬ط§ط­/g, 'بنجاح')
      .replace(/ط§ظ„ظ…ط®ط²ظˆظ†/g, 'المخزون')
      .replace(/ط§ظ„ط·ظٹط§ط±/g, 'الطيار')
      .replace(/ط§ظ„ط¹ط§ظ…ظ„/g, 'العامل')
      .replace(/ط§ظ„ظ…ظˆط¸ظپ/g, 'الموظف')
      .replace(/ط§ظ„ظ…ظ†طھط¬/g, 'المنتج')
      .replace(/طھط­ط¯ظٹط«/g, 'تحديث')
      .replace(/ط³ط¹ط±/g, 'سعر')
      .replace(/ط±طµظٹط¯/g, 'رصيد')
      .replace(/ظ…ط·ظ„ظˆط¨/g, 'مطلوب')
      .replace(/ظ…ظƒطھظ…ظ„/g, 'مكتمل')
      .replace(/ظ…ط±طھط¬ط¹/g, 'مرتجع')
      .replace(/ظپط§طھظˆط±ط©/g, 'فاتورة')
      .replace(/ط§ظ„ظ…ط´طھط±ظٹط§طھ/g, 'المشتريات')
      .replace(/ط§ظ„ط³ط­ط§ط¨ط©/g, 'السحابة')
      .replace(/ط§ظ„ط³ط­ط§ط¨ظٹ/g, 'السحابي');
  }

  showToast(message, type = 'info') {
    const toast = document.createElement('div');
    const colors = {
      success: 'bg-emerald-600 text-white',
      error: 'bg-rose-600 text-white',
      warning: 'bg-amber-600 text-white',
      info: 'bg-gray-900 dark:bg-gray-100 text-white dark:text-gray-900'
    };

    const cleanMsg = this.cleanText(message);
    toast.className = `fixed bottom-20 sm:bottom-6 start-6 z-[9999] px-4 py-3 rounded-2xl shadow-2xl flex items-center gap-2 text-xs sm:text-sm font-bold animate-drawer-slide-up ${colors[type] || colors.info}`;
    toast.innerHTML = `<span>${cleanMsg}</span>`;
    document.body.appendChild(toast);

    setTimeout(() => {
      toast.style.opacity = '0';
      setTimeout(() => toast.remove(), 300);
    }, 2800);
  }

  showLoading(show, message = '') {
    const loader = document.getElementById('global-loader');
    const msgEl = document.getElementById('global-loader-msg');
    if (!loader) return;
    if (show) {
      if (msgEl) msgEl.textContent = message;
      loader.classList.remove('hidden');
      loader.style.display = 'flex';
    } else {
      loader.classList.add('hidden');
      loader.style.display = 'none';
    }
  }

  /* ==================== DREAMSOFT POS LAYOUT & CLOCK ENGINE ==================== */
  togglePosLayoutMode(forceMode) {
    if (window.innerWidth < 1024) return; // Strict lock: mobile always stays in original view!
    const currentMode = localStorage.getItem('pos_desktop_layout_mode') || 'dreamsoft';
    const newMode = forceMode || (currentMode === 'dreamsoft' ? 'catalog' : 'dreamsoft');
    localStorage.setItem('pos_desktop_layout_mode', newMode);
    this.applyPosLayoutMode(newMode);
    this.showToast(newMode === 'dreamsoft' ? '🖥️ تم التبديل إلى مظهر كاشير دريم سوفت' : '🛍️ تم التبديل إلى مظهر الكتالوج المصور', 'info');
  }

  applyPosLayoutMode(mode) {
    const dsView = document.getElementById('view-pos-dreamsoft');
    const classicPos = document.getElementById('view-pos');
    const modeLabel = document.getElementById('pos-layout-mode-label');

    // STRICT MOBILE SAFETY LOCK: On mobile screens (< 1024px), NEVER activate dreamsoft layout!
    if (window.innerWidth < 1024) {
      if (dsView) {
        dsView.classList.add('hidden');
        dsView.style.display = 'none';
      }
      if (classicPos && this.currentView === 'pos') {
        classicPos.classList.remove('hidden', 'lg:hidden');
        classicPos.style.display = '';
      }
      return;
    }

    // DESKTOP ONLY (>= 1024px)
    if (this.currentView !== 'pos') return;

    if (mode === 'catalog') {
      if (dsView) {
        dsView.classList.add('hidden');
        dsView.style.display = 'none';
      }
      if (classicPos) {
        classicPos.classList.remove('hidden', 'lg:hidden');
        classicPos.style.display = '';
      }
      if (modeLabel) modeLabel.textContent = '🖥️ مظهر دريم سوفت';
    } else {
      if (classicPos) {
        classicPos.classList.add('lg:hidden');
        classicPos.style.display = 'none';
      }
      if (dsView) {
        dsView.classList.remove('hidden');
        dsView.style.display = 'flex';
      }
      if (modeLabel) modeLabel.textContent = '🛍️ مظهر الكتالوج';
    }
    if (window.lucide) window.lucide.createIcons();
    this.renderDsFastItems();
    window.cart?.render();
  }

  // ==================== DREAMSOFT ITEM SEARCH MODAL (F1) ====================
  openDsProductSearchModal() {
    const modal = document.getElementById('ds-product-search-modal');
    if (!modal) return;
    modal.classList.remove('hidden');
    this.populateDsModalCategories();
    this.filterDsSearchModal('');
    const input = document.getElementById('ds-modal-search-input');
    if (input) {
      input.value = '';
      setTimeout(() => {
        input.focus();
        input.select();
      }, 50);
    }
    if (window.lucide) window.lucide.createIcons();
  }

  closeDsProductSearchModal() {
    const modal = document.getElementById('ds-product-search-modal');
    if (modal) modal.classList.add('hidden');
    const barcodeInp = document.getElementById('ds-barcode-input') || document.getElementById('ds-purch-barcode-input');
    if (barcodeInp) barcodeInp.focus();
  }

  populateDsModalCategories() {
    const select = document.getElementById('ds-modal-cat-filter');
    if (!select || !this.categories) return;
    const current = select.value;
    select.innerHTML = '<option value="">جميع الأقسام</option>' + 
      this.categories.map(c => `<option value="${c.id || c.name}">${c.name}</option>`).join('');
    if (current) select.value = current;
  }

  filterDsSearchModal(query) {
    if (query === undefined) {
      query = document.getElementById('ds-modal-search-input')?.value || '';
    }
    query = (query || '').trim().toLowerCase();
    const catFilter = document.getElementById('ds-modal-cat-filter')?.value || '';
    const tbody = document.getElementById('ds-modal-search-table-body');
    const badge = document.getElementById('ds-modal-results-badge');
    if (!tbody) return;

    let list = this.products || [];
    if (catFilter) {
      list = list.filter(p => (p.category_id == catFilter || p.category_name == catFilter || p.category == catFilter));
    }
    if (query) {
      list = list.filter(p => {
        const name = (p.name || '').toLowerCase();
        const bc = (p.barcode || '').toLowerCase();
        const code = String(p.local_code || p.id || '').toLowerCase();
        return name.includes(query) || bc.includes(query) || code.includes(query);
      });
    }

    const displayList = list.slice(0, 60);
    if (badge) badge.textContent = `${list.length} صنف`;
    this._dsModalFilteredProducts = displayList;
    this._dsModalSelectedIdx = 0;

    if (displayList.length === 0) {
      tbody.innerHTML = `
        <tr>
          <td colspan="8" class="text-center py-10 text-[#6E6561] dark:text-gray-400 font-bold">
            لم يتم العثور على أصناف مطابقة لكلمة البحث
          </td>
        </tr>
      `;
      return;
    }

    tbody.innerHTML = displayList.map((p, idx) => {
      const isWeight = p.unit_type === 'weight' || p.unit === 'كجم';
      const code = p.local_code || p.barcode || p.id;
      const stockVal = parseFloat(p.stock || 0);
      const stockBadge = stockVal > 0 
        ? `<span class="px-2 py-0.5 rounded-full bg-emerald-50 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300 border border-emerald-200/70 dark:border-emerald-800/50 font-mono font-bold text-[10px]">${stockVal}</span>`
        : `<span class="px-2 py-0.5 rounded-full bg-rose-50 dark:bg-rose-950/60 text-[#B92B2F] dark:text-rose-300 border border-rose-200/70 dark:border-rose-800/50 font-mono font-bold text-[10px]">0</span>`;

      return `
        <tr id="ds-modal-row-${idx}" onclick="window.app?.selectDsModalRowIndex(${idx})" ondblclick="window.app?.selectDsModalItem(${p.id})" class="ds-modal-row cursor-pointer transition ${idx === 0 ? '!bg-[#FBF1F1] dark:!bg-[#3A2627] font-bold' : 'bg-white dark:bg-[#1E1B1C]'} hover:bg-[#F2EFEA] dark:hover:bg-[#2F2A2B]">
          <td class="text-center font-mono text-[#6E6561] dark:text-gray-400 py-2 px-1 text-[11px]">${idx + 1}</td>
          <td class="font-mono font-bold text-[#4A4240] dark:text-gray-300 py-2 px-2 text-[11px] truncate max-w-[95px]">${code}</td>
          <td class="py-2 px-2 font-bold text-[#231F20] dark:text-white text-xs truncate max-w-xs">${p.name}</td>
          <td class="text-center text-[#6E6561] dark:text-gray-300 py-2 px-1 text-[11px] truncate max-w-[100px]">${p.category_name || p.category || '-'}</td>
          <td class="text-center font-bold text-[#4A4240] dark:text-gray-300 py-2 px-1 text-[11px]">${p.unit || (isWeight ? 'كجم' : 'قطعة')}</td>
          <td class="text-center font-mono font-black text-xs text-[#B92B2F] dark:text-[#EFCC7A] py-2 px-2 whitespace-nowrap">${parseFloat(p.price || 0).toFixed(2)} ج.م</td>
          <td class="text-center py-2 px-1">${stockBadge}</td>
          <td class="text-center py-2 px-1">
            <button type="button" onclick="event.stopPropagation(); window.app?.selectDsModalItem(${p.id})" class="px-2.5 py-1 rounded-lg bg-[#B92B2F] hover:bg-[#982025] text-white font-bold text-[11px] transition active:scale-95 cursor-pointer whitespace-nowrap">
              إضافة
            </button>
          </td>
        </tr>
      `;
    }).join('');
  }

  selectDsModalRowIndex(idx) {
    this._dsModalSelectedIdx = idx;
    document.querySelectorAll('.ds-modal-row').forEach((r, i) => {
      if (i === idx) {
        r.classList.add('!bg-[#FBF1F1]', 'dark:!bg-[#3A2627]', 'font-bold');
        r.classList.remove('bg-white', 'dark:bg-[#1E1B1C]');
        r.scrollIntoView({ block: 'nearest' });
      } else {
        r.classList.remove('!bg-[#FBF1F1]', 'dark:!bg-[#3A2627]', 'font-bold');
        r.classList.add('bg-white', 'dark:bg-[#1E1B1C]');
      }
    });
  }

  handleDsSearchKeydown(e) {
    if (!this._dsModalFilteredProducts || this._dsModalFilteredProducts.length === 0) return;
    const len = this._dsModalFilteredProducts.length;

    if (e.key === 'ArrowDown') {
      e.preventDefault();
      this._dsModalSelectedIdx = (this._dsModalSelectedIdx + 1) % len;
      this.selectDsModalRowIndex(this._dsModalSelectedIdx);
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      this._dsModalSelectedIdx = (this._dsModalSelectedIdx - 1 + len) % len;
      this.selectDsModalRowIndex(this._dsModalSelectedIdx);
    } else if (e.key === 'Enter') {
      e.preventDefault();
      const selected = this._dsModalFilteredProducts[this._dsModalSelectedIdx];
      if (selected) {
        this.selectDsModalItem(selected.id);
      }
    } else if (e.key === 'Escape') {
      e.preventDefault();
      this.closeDsProductSearchModal();
    }
  }

  selectDsModalItem(productId) {
    const prod = this.products?.find(p => p.id == productId);
    if (!prod) return;

    if (this.currentView === 'expenses' || this.currentView === 'purchases') {
      window.purchasesController?.openProductEntryModal(prod);
      this.closeDsProductSearchModal();
      return;
    }

    const multInput = document.getElementById('ds-qty-multiplier');
    const mult = multInput ? (parseFloat(multInput.value) || 1) : 1;
    window.cart?.addItem(prod, mult);
    window.posScanner?.playSuccessBeep();
    if (multInput) multInput.value = 1;
    this.closeDsProductSearchModal();
    window.app?.showToast(`تمت إضافة (${prod.name}) إلى الفاتورة`, 'info');
  }

  startDsClock() {
    const clockEl = document.getElementById('ds-live-clock');
    if (!clockEl) return;
    const update = () => {
      const now = new Date();
      const d = String(now.getDate()).padStart(2, '0');
      const m = String(now.getMonth() + 1).padStart(2, '0');
      const y = now.getFullYear();
      let hours = now.getHours();
      const minutes = String(now.getMinutes()).padStart(2, '0');
      const seconds = String(now.getSeconds()).padStart(2, '0');
      const ampm = hours >= 12 ? 'PM' : 'AM';
      hours = hours % 12 || 12;
      const h = String(hours).padStart(2, '0');
      const formatted = `${d}/${m}/${y} ${h}:${minutes}:${seconds} ${ampm}`;
      if ('value' in clockEl) {
        clockEl.value = formatted;
      }
      clockEl.textContent = formatted;
    };
    update();
    if (!this._dsClockInterval) {
      this._dsClockInterval = setInterval(update, 1000);
    }
  }

  renderDsFastItems() {
    const grid = document.getElementById('ds-fast-items-grid');
    if (!grid) return;
    if (!this.products || this.products.length === 0) {
      grid.innerHTML = '<span class="text-[10px] text-gray-400 col-span-2 text-center py-2">لا توجد أصناف سريعة</span>';
      return;
    }
    // Filter items without barcode or weight items or top 10 products
    const fast = this.products.filter(p => !p.barcode || p.unit_type === 'weight' || p.unit === 'كجم').slice(0, 10);
    const itemsToShow = fast.length >= 4 ? fast : this.products.slice(0, 10);

    grid.innerHTML = itemsToShow.map(p => {
      const isWeight = p.unit_type === 'weight' || p.unit === 'كجم';
      return `
        <button type="button" onclick="window.cart?.addItem(window.app?.products?.find(x => x.id == ${p.id}), 1)" class="p-1.5 rounded-xl bg-slate-50 hover:bg-indigo-50 dark:bg-slate-700/60 dark:hover:bg-slate-700 border border-slate-200 dark:border-slate-600 flex flex-col justify-between text-right transition cursor-pointer active:scale-95 shadow-2xs group min-h-[46px]">
          <span class="text-[11px] font-bold text-slate-800 dark:text-slate-200 truncate w-full group-hover:text-indigo-600 dark:group-hover:text-indigo-400" title="${p.name}">${p.name}</span>
          <div class="flex items-center justify-between w-full mt-0.5">
            <span class="text-[10px] font-mono font-black text-emerald-600 dark:text-emerald-400">${parseFloat(p.price || 0).toFixed(2)} ج.م</span>
            ${isWeight ? '<span class="text-[8px] px-1 bg-amber-100 dark:bg-amber-950 text-amber-700 dark:text-amber-300 rounded font-bold">⚖️ وزن</span>' : ''}
          </div>
        </button>
      `;
    }).join('');
  }

  toggleFullscreen() {
    if (!document.fullscreenElement) {
      document.documentElement.requestFullscreen().catch(err => console.warn(err));
    } else {
      if (document.exitFullscreen) {
        document.exitFullscreen().catch(err => console.warn(err));
      }
    }
  }

}

function initApp() {
  if (!window.app) {
    window.app = new App();
    window.app.init();
  }
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initApp);
} else {
  initApp();
}
