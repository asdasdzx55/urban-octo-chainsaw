/**
 * Syrian Home POS - Cart & Checkout Engine
 * Manages items, discounts, totals, cash change calculation, and thermal receipt generation.
 */

class POSCart {
  constructor() {
    this.items = [];
    this.discountAmount = 0;
    this.taxRate = 0; // Default 0% or customizable
    this.paymentFeeType = 'percent'; // 'percent' or 'fixed'
    this.paymentFeeVal = 0; // variable fee/tax on payment method
    this.paymentMethod = 'cash'; // 'cash', 'instapay', 'vodafone_cash', 'card'
    this.orderType = 'hall'; // 'hall' (استلام بالمحل) or 'delivery' (توصيل منزلي)
    this.deliveryPayMode = 'cod'; // 'cod' (تحصيل عند الاستلام - آجل) or 'prepaid' (مدفوعة مسبقاً)
    this.deliveryPrepaidMethod = 'instapay'; // 'instapay', 'vodafone_cash', 'card', 'cash_store'
    this.deliveryPrepaidRef = '';
    this.customerName = 'عميل نقدي';
    this.customerPhone = '';
    this.customerAddress = '';
    this.deliveryPerson = 'ديلفري غير معروف';
    this.deliveryFee = 0;
    this.cashierNotes = 'كاشير 1';
    this.paidAmount = 0;
    this.instapayRef = '';
    this.vodafoneRef = '';
    this.lastInvoice = null;
    try {
      const completed = JSON.parse(localStorage.getItem('pos_completed_orders') || '[]');
      if (completed.length > 0) this.lastInvoice = completed[0];
    } catch(e) {}
    // Restore active cart from localStorage on startup / page reload
    this.loadFromStorage();
  }

  /* ==================== CART ITEM ACTIONS ==================== */
  addItem(product, qty = 1) {
    if (!product) return;

    const isWeight = product.unit_type === 'weight' || product.unit === 'كجم' || product.is_weight || (typeof qty === 'number' && qty % 1 !== 0);
    const unitType = isWeight ? 'weight' : 'piece';
    const unitLabel = isWeight ? 'كجم' : 'قطعة';

    const cartKey = String(product.id);
    const existingIndex = this.items.findIndex(i => !i.is_pack && String(i.product_id) === String(product.id));
    const validQty = parseFloat(parseFloat(qty).toFixed(3));

    if (existingIndex > -1) {
      this.items[existingIndex].qty = parseFloat((this.items[existingIndex].qty + validQty).toFixed(3));
    } else {
      this.items.push({
        cart_key: cartKey,
        product_id: product.id,
        name: product.name,
        qty: validQty,
        price: parseFloat(product.price || 0),
        cost: parseFloat(product.cost || 0),
        barcode: product.barcode || '',
        local_code: product.local_code || '',
        unit_type: unitType,
        unit: unitLabel,
        is_pack: 0,
        pack_multiplier: 1
      });
    }

    this.render();
    const qtyDisplay = isWeight ? `${validQty.toFixed(3)} ${unitLabel}` : `${validQty} ${unitLabel}`;
    window.app?.showToast(`تمت إضافة: ${product.name} (${qtyDisplay})`, 'success');
  }

  addPackItem(product, qty = 1) {
    if (!product) return;

    const cartKey = `${product.id}_pack`;
    const existingIndex = this.items.findIndex(i => i.is_pack && String(i.product_id) === String(product.id));
    const validQty = Math.max(1, parseInt(qty, 10) || 1);
    const packPrice = parseFloat(product.pack_price || product.price || 0);
    const packMultiplier = parseFloat(product.pack_qty || 1);
    const packName = (product.pack_name && product.pack_name.trim()) 
      ? product.pack_name.trim() 
      : `${product.name} (دستة/كرتونة)`;

    if (existingIndex > -1) {
      this.items[existingIndex].qty += validQty;
    } else {
      this.items.push({
        cart_key: cartKey,
        product_id: product.id,
        name: packName,
        qty: validQty,
        price: packPrice,
        cost: parseFloat(product.cost || 0) * packMultiplier,
        barcode: product.pack_barcode || product.barcode || '',
        local_code: product.local_code || '',
        unit_type: 'pack',
        unit: 'دستة/كرتونة',
        is_pack: 1,
        pack_name: packName,
        pack_multiplier: packMultiplier
      });
    }

    this.render();
    window.app?.showToast(`تمت إضافة كرتونة/دستة: ${packName} (${validQty}) 📦`, 'success');
  }

  async addProductByBarcode(barcode, customQty = null) {
    const rawCode = String(barcode || '').trim();
    if (!rawCode) return;

    const multInput = document.getElementById('ds-qty-multiplier');
    const mult = customQty !== null ? Math.max(0.001, parseFloat(customQty)) : (multInput ? Math.max(1, parseFloat(multInput.value) || 1) : 1);

    // 0. Check if this barcode matches a pack barcode in cached products
    let matchedPack = window.app?.products?.find(p => p.has_pack == 1 && String(p.pack_barcode || '').trim() === rawCode);
    if (matchedPack) {
      this.addPackItem(matchedPack, mult);
      if (multInput) multInput.value = 1;
      return;
    }

    // Parse barcode according to Syrian Home Scale & Retail rules
    const parsed = window.BarcodeParser ? window.BarcodeParser.parse(rawCode) : {
      isValid: true,
      isScale: /^20\d{10,11}$/.test(rawCode.replace(/\D/g, '')),
      originalBarcode: rawCode,
      itemCode: rawCode.slice(2, 7),
      itemCodeNumeric: String(parseInt(rawCode.slice(2, 7), 10) || rawCode.slice(2, 7)),
      quantity: parseFloat((parseInt(rawCode.slice(7, 12), 10) / 1000).toFixed(3)) || 1,
      weight: parseFloat((parseInt(rawCode.slice(7, 12), 10) / 1000).toFixed(3)) || null,
      unitType: 'weight',
      unit: 'كجم'
    };

    // 1. Check local cached products first for instant response (prioritized exact match)
    let product = window.BarcodeParser
      ? window.BarcodeParser.findBestMatch(parsed, window.app?.products || [])
      : window.app?.products?.find(p => {
          const pBarcode = String(p.barcode || '').trim();
          const pLocal = String(p.local_code || '').trim().toLowerCase();
          const code = String(parsed.itemCode || '').toLowerCase();
          return (pBarcode && pBarcode === code) || (pLocal && pLocal === code);
        });

    if (product) {
      const finalQty = parsed.isScale ? parsed.quantity : mult;
      const productToAdd = parsed.isScale ? {
        ...product,
        unit_type: 'weight',
        unit: 'كجم',
        is_weight: true
      } : product;

      this.addItem(productToAdd, finalQty);
      if (multInput) multInput.value = 1;
      return;
    }

    // 2. Otherwise query API directly
    try {
      window.app?.showLoading(true, 'جاري البحث عن الصنف في السيرفر...');
      let res = null;

      if (parsed.isScale) {
        // Query by extracted 5-digit item code first
        res = await window.api.lookupBarcode(parsed.itemCode);
        if (!res || !res.success || !res.product) {
          res = await window.api.lookupBarcode(parsed.originalBarcode);
        }
      } else {
        res = await window.api.lookupBarcode(parsed.originalBarcode);
      }

      window.app?.showLoading(false);

      if (res && res.success && res.product) {
        if (res.is_pack_match || (res.product.has_pack == 1 && String(res.product.pack_barcode || '').trim() === rawCode)) {
          this.addPackItem(res.product, 1);
          return;
        }

        const productToAdd = parsed.isScale ? {
          ...res.product,
          unit_type: 'weight',
          unit: 'كجم',
          is_weight: true
        } : res.product;

        this.addItem(productToAdd, parsed.quantity);
      } else {
        window.posScanner?.playErrorTone();
        const errorMsg = parsed.isScale
          ? `لم يتم العثور على صنف ميزان بكود: ${parsed.itemCode} (وزن: ${parsed.weight} كجم)`
          : `لم يتم العثور على صنف بالباركود: ${parsed.originalBarcode}`;
        window.app?.showToast(errorMsg, 'error');
      }
    } catch (e) {
      window.app?.showLoading(false);
      window.posScanner?.playErrorTone();
      const notFoundMsg = parsed.isScale
        ? `الصنف غير مسجل بكود ميزان: ${parsed.itemCode}`
        : `الباركود غير مسجل: ${parsed.originalBarcode}`;
      window.app?.showToast(notFoundMsg, 'error');
    }
  }

  updateQty(key, newQty) {
    const item = this.items.find(i => String(i.cart_key || i.product_id) === String(key) || (i.product_id === key && !i.is_pack));
    if (!item) return;

    if (newQty <= 0) {
      this.removeItem(key);
    } else {
      item.qty = parseFloat(newQty);
      this.render();
    }
  }

  removeItem(key) {
    this.items = this.items.filter(i => String(i.cart_key || i.product_id) !== String(key) && !(i.product_id === key && !i.is_pack));
    this.render();
  }

  /* ==================== CART PERSISTENCE (LOCALSTORAGE) ==================== */
  saveToStorage() {
    try {
      if (this.items && this.items.length > 0) {
        const state = {
          items: this.items,
          discountAmount: this.discountAmount,
          taxRate: this.taxRate,
          paymentMethod: this.paymentMethod,
          orderType: this.orderType,
          deliveryPayMode: this.deliveryPayMode,
          deliveryPrepaidMethod: this.deliveryPrepaidMethod,
          deliveryPrepaidRef: this.deliveryPrepaidRef,
          deliveryFee: this.deliveryFee,
          deliveryPerson: this.deliveryPerson,
          customerName: this.customerName,
          customerPhone: this.customerPhone,
          customerAddress: this.customerAddress,
          customerCode: this.customerCode || '',
          editingOrderId: this.editingOrderId,
          cashierNotes: this.cashierNotes,
          paidAmount: this.paidAmount,
          timestamp: Date.now()
        };
        localStorage.setItem('pos_active_cart', JSON.stringify(state));
      } else {
        localStorage.removeItem('pos_active_cart');
      }
    } catch (e) {
      console.warn('[POSCart] Error saving cart to storage:', e);
    }
  }

  loadFromStorage() {
    try {
      const saved = localStorage.getItem('pos_active_cart');
      if (!saved) return false;
      const data = JSON.parse(saved);
      if (data && Array.isArray(data.items) && data.items.length > 0) {
        this.items = data.items.map(item => ({
          cart_key: item.cart_key || String(item.product_id),
          product_id: item.product_id,
          name: item.name,
          qty: parseFloat(item.qty || 1),
          price: parseFloat(item.price || 0),
          cost: parseFloat(item.cost || 0),
          barcode: item.barcode || '',
          local_code: item.local_code || '',
          unit_type: item.unit_type || 'piece',
          unit: item.unit || 'قطعة',
          is_pack: item.is_pack ? 1 : 0,
          pack_name: item.pack_name || '',
          pack_multiplier: item.pack_multiplier || 1
        }));

        this.discountAmount = Math.max(0, parseFloat(data.discountAmount || 0));
        this.taxRate = parseFloat(data.taxRate || 0);
        this.paymentMethod = data.paymentMethod || 'cash';
        this.orderType = data.orderType || 'hall';
        this.deliveryPayMode = data.deliveryPayMode || 'cod';
        this.deliveryPrepaidMethod = data.deliveryPrepaidMethod || 'instapay';
        this.deliveryPrepaidRef = data.deliveryPrepaidRef || '';
        this.deliveryFee = parseFloat(data.deliveryFee || 0);
        this.deliveryPerson = data.deliveryPerson || 'ديلفري غير معروف';
        this.customerName = data.customerName || 'عميل نقدي';
        this.customerPhone = data.customerPhone || '';
        this.customerAddress = data.customerAddress || '';
        this.customerCode = data.customerCode || '';
        this.editingOrderId = data.editingOrderId || null;
        this.cashierNotes = data.cashierNotes || 'كاشير 1';
        this.paidAmount = parseFloat(data.paidAmount || 0);
        return true;
      }
    } catch (e) {
      console.warn('[POSCart] Error restoring cart from storage:', e);
    }
    return false;
  }

  clearCart(confirmBefore = false) {
    if (confirmBefore && this.items.length > 0) {
      if (!confirm('هل أنت متأكد من تفريغ سلة المبيعات وحذف جميع الأصناف؟')) return;
    }
    this.items = [];
    this.discountAmount = 0;
    this.paidAmount = 0;
    this.instapayRef = '';
    this.vodafoneRef = '';
    this.orderType = 'hall';
    this.deliveryPayMode = 'cod';
    this.deliveryPrepaidMethod = 'instapay';
    this.deliveryPrepaidRef = '';
    this.deliveryFee = 0;
    this.deliveryPerson = 'ديلفري غير معروف';
    this.customerAddress = '';
    this.customerPhone = '';
    this.customerName = 'عميل نقدي';
    this.customerCode = '';
    this.editingOrderId = null;
    this.editingOrderData = null;
    try {
      localStorage.removeItem('pos_active_cart');
    } catch(e) {}
    this.render();
  }

  setDiscount(amount) {
    this.discountAmount = Math.max(0, parseFloat(amount || 0));
    this.render();
  }

  /* ==================== CALCULATIONS ==================== */
  getSubtotal() {
    return this.items.reduce((sum, item) => sum + (item.price * item.qty), 0);
  }

  getPaymentFee() {
    const isDelivery = this.orderType === 'delivery';
    const pm = isDelivery 
      ? (this.deliveryPayMode === 'prepaid' ? this.deliveryPrepaidMethod : 'cash')
      : this.paymentMethod;

    if (pm === 'cash' || pm === 'cash_store' || (isDelivery && this.deliveryPayMode === 'cod')) {
      return 0;
    }

    const subtotal = this.getSubtotal();
    const afterDiscount = Math.max(0, subtotal - this.discountAmount);
    const val = parseFloat(this.paymentFeeVal || 0);

    if (val <= 0) return 0;

    if (this.paymentFeeType === 'percent') {
      return Math.round((afterDiscount * (val / 100)) * 100) / 100;
    } else {
      return val;
    }
  }

  getTotal() {
    const subtotal = this.getSubtotal();
    const afterDiscount = Math.max(0, subtotal - this.discountAmount);
    const tax = afterDiscount * (this.taxRate / 100);
    const paymentFee = this.getPaymentFee();
    const delivery = this.orderType === 'delivery' ? parseFloat(this.deliveryFee || 0) : 0;
    return afterDiscount + tax + paymentFee + delivery;
  }

  getTotalItemsCount() {
    return this.items.reduce((sum, item) => sum + item.qty, 0);
  }

  getChange() {
    if (this.paymentMethod !== 'cash') return 0;
    const total = this.getTotal();
    const paid = parseFloat(this.paidAmount || 0);
    return Math.max(0, paid - total);
  }

  /* ==================== CUSTOMER AUTOFILL BY PHONE ==================== */
  onCustomerPhoneInput(phone) {
    this.customerPhone = (phone || '').trim();
    if (this._phoneLookupTimer) clearTimeout(this._phoneLookupTimer);

    const clean = this.customerPhone.replace(/[^0-9]/g, '');
    const infoBanner = document.getElementById('checkout-customer-info-banner');

    if (clean.length < 8) {
      if (infoBanner) infoBanner.classList.add('hidden');
      return;
    }

    // Debounce lookup by 250ms
    this._phoneLookupTimer = setTimeout(() => {
      this.lookupCustomerByPhone(clean);
    }, 250);
  }

  async lookupCustomerByPhone(cleanPhone) {
    // 1. Fast lookup from local completed orders (instant match)
    try {
      const completed = JSON.parse(localStorage.getItem('pos_completed_orders') || '[]');
      const match = completed.find(o => {
        const p = (o.customer_phone || o.phone || '').replace(/[^0-9]/g, '');
        return p && (p === cleanPhone || p.endsWith(cleanPhone.slice(-9)) || cleanPhone.endsWith(p.slice(-9)));
      });

      if (match && (match.customer_name || match.address || match.customer_address)) {
        this.applyCustomerData({
          name: match.customer_name,
          phone: cleanPhone,
          address: match.address || match.customer_address || '',
          total_orders: 1,
          is_local: true
        });
      }
    } catch (e) {}

    // 2. Lookup from Central Backend Database
    try {
      const res = await window.api.getCustomerByPhone(cleanPhone);
      if (res && res.success && res.found && res.customer) {
        this.applyCustomerData(res.customer);
      }
    } catch (e) {
      console.warn('Backend customer phone lookup notice:', e);
    }
  }

  applyCustomerData(customer) {
    const infoBanner = document.getElementById('checkout-customer-info-banner');
    const infoText = document.getElementById('checkout-customer-info-text');
    const nameInput = document.getElementById('checkout-delivery-customer-name');
    const addrInput = document.getElementById('checkout-delivery-customer-address');

    const validName = customer.name && !['عميل نقدي', 'عميل كاشير', 'عميل دليفري'].includes(customer.name) ? customer.name : '';
    const validAddr = customer.address || '';

    if (validName && nameInput && (!nameInput.value || nameInput.value === 'عميل دليفري')) {
      nameInput.value = validName;
      this.customerName = validName;
      nameInput.classList.add('ring-2', 'ring-emerald-500');
      setTimeout(() => nameInput.classList.remove('ring-2', 'ring-emerald-500'), 1500);
    }

    if (validAddr && addrInput && !addrInput.value) {
      addrInput.value = validAddr;
      this.customerAddress = validAddr;
      addrInput.classList.add('ring-2', 'ring-emerald-500');
      setTimeout(() => addrInput.classList.remove('ring-2', 'ring-emerald-500'), 1500);
    }

    if (infoBanner && infoText && (validName || validAddr)) {
      const stats = [];
      if (customer.total_orders) stats.push(`${customer.total_orders} طلب`);
      if (parseFloat(customer.total_spent || 0) > 0) stats.push(`${parseFloat(customer.total_spent).toFixed(0)} ج.م`);
      if (customer.governorate && customer.governorate !== 'القاهرة') stats.push(customer.governorate);
      
      const statsBadge = stats.length > 0 ? ` <span class="bg-emerald-100 text-emerald-800 text-[11px] font-bold px-2 py-0.5 rounded-full mr-1">${stats.join(' • ')}</span>` : '';
      const mapLink = customer.map_url ? ` <a href="${customer.map_url}" target="_blank" class="text-blue-600 hover:text-blue-800 underline text-xs font-semibold mr-1 inline-flex items-center gap-0.5">📍 موقع GPS</a>` : '';

      infoText.innerHTML = `✨ <b>عميل مسجل:</b> ${validName || 'بيانات محفوظة'}${statsBadge}${mapLink} - تم استرجاع العنوان والاسم تلقائياً`;
      infoBanner.classList.remove('hidden');
      if (window.lucide) window.lucide.createIcons();
    }
  }

  clearCustomerAutofill() {
    const nameInput = document.getElementById('checkout-delivery-customer-name');
    const addrInput = document.getElementById('checkout-delivery-customer-address');
    const infoBanner = document.getElementById('checkout-customer-info-banner');

    if (nameInput) nameInput.value = '';
    if (addrInput) addrInput.value = '';
    this.customerName = 'عميل دليفري';
    this.customerAddress = '';
    if (infoBanner) infoBanner.classList.add('hidden');
  }

  /* ==================== CHECKOUT & SUBMIT SALE ==================== */
  async checkout(shouldPrint = true) {
    if (this.editingOrderId) {
      return await this.saveOrderEdits();
    }
    if (this.isSubmitting) {
      console.warn('Checkout already in progress, ignoring duplicate trigger.');
      return;
    }
    if (this.items.length === 0) {
      window.app?.showToast('سلة المشتريات فارغة!', 'error');
      return;
    }

    this.isSubmitting = true;
    const submitBtn = document.getElementById('btn-submit-payment');
    const saveOnlyBtn = document.getElementById('btn-submit-save-only');
    if (submitBtn) submitBtn.disabled = true;
    if (saveOnlyBtn) saveOnlyBtn.disabled = true;

    const total = this.getTotal();

    const isDelivery = this.orderType === 'delivery';
    const deliveryFee = isDelivery ? parseFloat(this.deliveryFee || 0) : 0;

    let paymentMethodLabel = 'كاش';
    let paidAmount = total;
    let amountToCollect = 0;
    let isCredit = 0;

    if (isDelivery) {
      if (this.deliveryPayMode === 'cod') {
        paymentMethodLabel = 'تحصيل عند الاستلام (آجل)';
        paidAmount = 0;
        amountToCollect = total;
        isCredit = 1;
      } else {
        const subLabel = this.deliveryPrepaidMethod === 'instapay' ? 'إنستاباي' : 
                         this.deliveryPrepaidMethod === 'vodafone_cash' ? 'فودافون كاش' : 
                         this.deliveryPrepaidMethod === 'card' ? 'فيزا' : 'كاش مقدماً';
        paymentMethodLabel = `مدفوع مسبقاً (${subLabel})`;
        paidAmount = total;
        amountToCollect = 0;
        isCredit = 0;
      }
    } else {
      paymentMethodLabel = this.paymentMethod === 'vodafone_cash' ? 'فودافون كاش' : 
                           this.paymentMethod === 'instapay' ? 'انستا باي' : 
                           this.paymentMethod === 'card' ? 'فيزا' : 'كاش';
      paidAmount = parseFloat(this.paidAmount || total);
      amountToCollect = 0;
    }

    // Prepare Sale Payload according to Syrian Home REST API & Delivery Spec
    const finalDeliveryPerson = isDelivery 
      ? ((this.deliveryPerson && this.deliveryPerson.trim()) ? this.deliveryPerson.trim() : 'ديلفري غير معروف')
      : '';

    const payload = {
      local_sale_id: Date.now(),
      source: 'phone_pos',
      customer_name: (this.customerName || (isDelivery ? 'عميل دليفري' : 'عميل نقدي')).trim(),
      customer_phone: (this.customerPhone || '').trim(),
      phone: (this.customerPhone || '').trim(),
      address: (this.customerAddress || '').trim(),
      delivery_person: finalDeliveryPerson,
      delivery_fee: deliveryFee,
      order_type: isDelivery ? 'delivery' : 'hall',
      delivery_pay_mode: isDelivery ? (this.deliveryPayMode || 'cod') : 'standard',
      delivery_prepaid_method: isDelivery ? (this.deliveryPrepaidMethod || 'instapay') : '',
      delivery_prepaid_ref: isDelivery ? (this.deliveryPrepaidRef || '') : '',
      payment_method: paymentMethodLabel,
      instapay_ref: isDelivery ? (this.deliveryPayMode === 'prepaid' && this.deliveryPrepaidMethod === 'instapay' ? this.deliveryPrepaidRef : '') : (this.paymentMethod === 'instapay' ? this.instapayRef : ''),
      vodafone_ref: isDelivery ? (this.deliveryPayMode === 'prepaid' && this.deliveryPrepaidMethod === 'vodafone_cash' ? this.deliveryPrepaidRef : '') : (this.paymentMethod === 'vodafone_cash' ? this.vodafoneRef : ''),
      total: total,
      total_amount: total,
      discount: this.discountAmount,
      tax: this.taxRate,
      payment_fee: this.getPaymentFee(),
      payment_fee_val: this.paymentFeeVal,
      payment_fee_type: this.paymentFeeType,
      cashier_notes: this.cashierNotes,
      paid_amount: paidAmount,
      amount_to_collect: amountToCollect,
      is_credit: isCredit,
      items: this.items.map(item => ({
        product_id: item.product_id,
        name: item.name,
        qty: item.qty,
        price: item.price,
        cost: item.cost,
        barcode: item.barcode,
        local_code: item.local_code || '',
        is_pack: item.is_pack ? 1 : 0,
        pack_multiplier: item.pack_multiplier || 1,
        deduct_qty: (item.qty || 1) * (item.pack_multiplier || 1)
      }))
    };

    if (shouldPrint) {
      payload.print_job = {
        job_type: 'receipt',
        printer_name: 'XP-80C',
        payload: this.buildCloudPrintPayload({
          order_id: '',
          invoice_barcode: `INV-${payload.local_sale_id}`,
          created_at: new Date().toLocaleString('ar-EG'),
          cashier: this.cashierNotes,
          customer_name: payload.customer_name,
          customer_phone: payload.customer_phone,
          phone: payload.customer_phone,
          address: payload.address,
          delivery_person: finalDeliveryPerson,
          delivery_fee: deliveryFee,
          order_type: isDelivery ? 'delivery' : 'hall',
          delivery_pay_mode: payload.delivery_pay_mode,
          payment_method: paymentMethodLabel,
          items: [...this.items],
          discount: this.discountAmount,
          total: total,
          paid_amount: paidAmount
        })
      };
    }

    try {
      window.app?.showLoading(true, shouldPrint ? 'جاري حفظ وطباعة الفاتورة...' : 'جاري حفظ الفاتورة في السيستم...');
      const result = await window.api.pushSale(payload);
      window.app?.showLoading(false);

      if (result && result.success) {
        window.posScanner?.playSuccessBeep();
        
        // Prepare Completed Invoice Data for Printing
        const realOrderId = result.order_id || result.remote_id || Date.now();
        const realBarcode = result.invoice_barcode || `INV-${realOrderId}`;
        const invoiceData = {
          order_id: realOrderId,
          id: realOrderId,
          invoice_barcode: realBarcode,
          created_at: new Date().toLocaleString('ar-EG'),
          cashier: this.cashierNotes,
          customer_name: this.customerName || (isDelivery ? 'عميل دليفري' : 'عميل نقدي'),
          customer_phone: this.customerPhone || '',
          phone: this.customerPhone || '',
          address: this.customerAddress || '',
          delivery_person: finalDeliveryPerson,
          delivery_fee: deliveryFee,
          order_type: isDelivery ? 'delivery' : 'hall',
          delivery_pay_mode: isDelivery ? (this.deliveryPayMode || 'cod') : 'standard',
          payment_method: paymentMethodLabel,
          items: [...this.items],
          subtotal: this.getSubtotal(),
          discount: this.discountAmount,
          payment_fee: this.getPaymentFee(),
          payment_fee_val: this.paymentFeeVal,
          payment_fee_type: this.paymentFeeType,
          total: total,
          paid_amount: paidAmount,
          amount_to_collect: amountToCollect,
          is_credit: isCredit,
          change: isDelivery ? 0 : this.getChange()
        };

        // Save to local completed orders cache for instant returns & offline lookup
        try {
          const completed = JSON.parse(localStorage.getItem('pos_completed_orders') || '[]');
          completed.unshift(invoiceData);
          if (completed.length > 200) completed.pop();
          localStorage.setItem('pos_completed_orders', JSON.stringify(completed));
        } catch(e) {}

        // Deduct local stock
        this.deductLocalStock(this.items);

        // Reset Cart
        this.clearCart();

        // Close Checkout modal if open
        document.getElementById('checkout-modal')?.classList.add('hidden');

        if (shouldPrint) {
          // Show Success Thermal Receipt Modal & Trigger Cloud / Hardware Print (1 round-trip when server already queued it)
          this.showReceiptModal(invoiceData);
          if (!result.print_queued && !result.already_recorded) {
            this.printViaCloudPrinter(invoiceData);
          }
          if (isDelivery) {
            window.app?.showToast(`🛵 تم حفظ أوردر الدليفري #${realOrderId} وخروج الفاتورة للطيار! (الفاتورة مؤقتة لحين محاسبة الدليفري)`, 'info');
          } else {
            window.app?.showToast(`تم حفظ الفاتورة #${realOrderId} وطباعتها بنجاح ✅`, 'success');
          }
        } else {
          // Saved without printing
          if (isDelivery) {
            window.app?.showToast(`🛵 تم حفظ أوردر الدليفري #${realOrderId} مؤقتاً لحين محاسبة الطيار`, 'info');
          } else {
            window.app?.showToast(`تم حفظ الفاتورة #${realOrderId} بنجاح بدون طباعة 💾✅`, 'success');
          }
        }

        // Update local reports and trigger product reload in background
        window.app?.refreshProductsQuietly();
      } else {
        throw new Error(result.message || 'فشل الاتصال بالسيرفر');
      }
    } catch (err) {
      window.app?.showLoading(false);

      // ==================== OFFLINE CHECKOUT FALLBACK ====================
      const offlineOrderId = `OFF-${Date.now().toString().slice(-6)}`;
      const invoiceData = {
        order_id: offlineOrderId,
        invoice_barcode: `INV-${offlineOrderId}`,
        created_at: new Date().toLocaleString('ar-EG'),
        cashier: this.cashierNotes,
        customer_name: this.customerName || (isDelivery ? 'عميل دليفري' : 'عميل نقدي'),
        customer_phone: this.customerPhone || '',
        phone: this.customerPhone || '',
        address: this.customerAddress || '',
        delivery_person: finalDeliveryPerson,
        delivery_fee: deliveryFee,
        order_type: isDelivery ? 'delivery' : 'hall',
        delivery_pay_mode: isDelivery ? (this.deliveryPayMode || 'cod') : 'standard',
        payment_method: paymentMethodLabel,
        items: [...this.items],
        subtotal: this.getSubtotal(),
        discount: this.discountAmount,
        total: total,
        paid_amount: paidAmount,
        amount_to_collect: amountToCollect,
        is_credit: isCredit,
        change: isDelivery ? 0 : this.getChange(),
        is_offline: true
      };

      // 1. Queue sale in Sync Manager for automatic cloud sync
      window.syncManager?.queueSale(payload, invoiceData);

      // 2. Save to local completed orders
      try {
        const completed = JSON.parse(localStorage.getItem('pos_completed_orders') || '[]');
        completed.unshift(invoiceData);
        if (completed.length > 200) completed.pop();
        localStorage.setItem('pos_completed_orders', JSON.stringify(completed));
      } catch(e) {}

      // 3. Deduct stock locally
      this.deductLocalStock(this.items);

      // 4. Reset cart
      this.clearCart();
      document.getElementById('checkout-modal')?.classList.add('hidden');
      window.posScanner?.playSuccessBeep();

      if (shouldPrint) {
        this.showReceiptModal(invoiceData);
        try {
          this.printReceiptDirectly();
        } catch(e) {}
        window.app?.showToast(`تم حفظ الفاتورة #${offlineOrderId} محلياً وطباعتها (وضع أوفلاين) 📦🖨️`, 'warning');
      } else {
        window.app?.showToast(`تم حفظ الفاتورة #${offlineOrderId} محلياً بدون طباعة (وضع أوفلاين) 💾📦`, 'info');
      }
    } finally {
      this.isSubmitting = false;
    this.editingOrderId = null;
    this.editingOrderData = null;
      const submitBtn = document.getElementById('btn-submit-payment');
      const saveOnlyBtn = document.getElementById('btn-submit-save-only');
      if (submitBtn) submitBtn.disabled = false;
      if (saveOnlyBtn) saveOnlyBtn.disabled = false;
    }
  }

  deductLocalStock(soldItems) {
    if (!Array.isArray(soldItems) || !window.app?.products) return;
    soldItems.forEach(sold => {
      const p = window.app.products.find(prod => prod.id === sold.product_id);
      if (p) {
        const curStock = parseFloat(p.stock || 0);
        const qty = parseFloat(sold.qty || 1);
        const mult = parseFloat(sold.pack_multiplier || 1);
        const deductQty = sold.is_pack ? (qty * mult) : qty;
        p.stock = Math.max(0, parseFloat((curStock - deductQty).toFixed(3)));
      }
    });
    try {
      localStorage.setItem('syrian_home_products', JSON.stringify(window.app.products));
      window.app.renderProducts();
    } catch(e) {}
  }

  /* ==================== NATURAL BLACK & WHITE RECEIPT RENDERING & PRINTING ==================== */
  buildReceiptHTML(inv) {
    if (!inv) return '';

    let pmDisplay = 'نقدي (كاش)';
    if (inv.payment_method === 'فودافون كاش' || inv.payment_method === 'vodafone_cash') {
      pmDisplay = 'فودافون كاش';
    } else if (inv.payment_method === 'انستا باي' || inv.payment_method === 'instapay') {
      pmDisplay = 'إنستاباي';
    } else if (inv.payment_method === 'فيزا' || inv.payment_method === 'card') {
      pmDisplay = 'بطاقة بنكية';
    } else if (inv.payment_method === 'آجل' || inv.payment_method === 'credit') {
      pmDisplay = 'حساب آجل (على ذمة العميل)';
    } else if (inv.payment_method) {
      pmDisplay = inv.payment_method;
    }

    const store = window.settingsController ? window.settingsController.getStoreInfo() : {
      store_name: 'سوبر ماركت المنزل السوري',
      store_phone: '01000000000',
      store_phone2: '',
      store_address: 'الفرع الرئيسي • شارع الجيش • خدمة التوصيل',
      receipt_sub: 'أشهى المنتجات والمواد الغذائية السورية والشرقية',
      receipt_footer: 'شكراً لزيارتكم • نسعد بخدمتكم دائماً ❤️'
    };

    const phones = [store.store_phone, store.store_phone2].filter(Boolean);
    const phonesText = phones.join(' • ');
    const totalQtyCount = inv.items ? inv.items.reduce((acc, itm) => acc + (parseFloat(itm.qty) || 1), 0) : 0;
    const isDelivery = inv.order_type === 'delivery' || inv.order_type === 'دليفري' || parseFloat(inv.delivery_fee) > 0 || !!inv.address;
    const isPrepaid = inv.delivery_pay_mode === 'prepaid' || (parseFloat(inv.paid_amount) >= parseFloat(inv.total) && inv.amount_to_collect === 0);
    const netTotal = parseFloat(inv.total || inv.total_price || 0);
    const deliveryFee = parseFloat(inv.delivery_fee || 0);
    const discountVal = parseFloat(inv.discount || inv.discount_amount || 0);
    const paidVal = parseFloat(inv.paid_amount || 0);
    const changeVal = paidVal >= netTotal ? (paidVal - netTotal) : 0;

    // Calculate Items Subtotal strictly BEFORE delivery and discount
    let subtotalVal = 0;
    if (Array.isArray(inv.items) && inv.items.length > 0) {
      subtotalVal = inv.items.reduce((acc, itm) => {
        const p = parseFloat(itm.price || itm.unit_price || 0);
        const q = parseFloat(itm.qty || itm.quantity || 1);
        return acc + (p * q);
      }, 0);
    }
    if (subtotalVal <= 0) {
      if (inv.subtotal && parseFloat(inv.subtotal) > 0) {
        const rawSub = parseFloat(inv.subtotal);
        if (Math.abs(rawSub - netTotal) < 0.01 && deliveryFee > 0) {
          subtotalVal = Math.max(0, netTotal - deliveryFee + discountVal);
        } else {
          subtotalVal = rawSub;
        }
      } else {
        subtotalVal = Math.max(0, netTotal - deliveryFee + discountVal);
      }
    }

    return `
      <div class="bw-receipt">
        
        <!-- Store Brand Header -->
        <div class="bw-header">
          <div class="bw-divider-top"></div>
          <h1 class="bw-title">${store.store_name}</h1>
          <div class="bw-stars">★  ★  ★</div>
          <div class="bw-sub">${store.receipt_sub || 'أشهى المنتجات والمواد الغذائية السورية والشرقية'}</div>
          <div class="bw-info"><b>الفرع:</b> ${store.store_address || 'الفرع الرئيسي • شارع الجيش • خدمة التوصيل'}</div>
          ${phonesText ? `<div class="bw-info"><b>هاتف وخدمة عملاء:</b> <span class="bw-mono">${phonesText}</span></div>` : ''}
          <div class="bw-tax-reg">س.ت: 45210  •  ر.ض: 541-890-332</div>
        </div>

        <!-- Framed Invoice Title Banner -->
        <div class="bw-title-banner">فاتورة مبيعات نقدية مبسطة</div>

        <!-- Invoice Details Box -->
        <table class="bw-meta-table">
          <tr>
            <td style="width: 50%;"><b>رقم الفاتورة:</b> <span class="bw-mono font-bold">#${inv.order_id}</span></td>
            <td style="width: 50%; text-align: left;"><b>التاريخ:</b> <span class="bw-mono">${inv.created_at || new Date().toLocaleString('ar-EG')}</span></td>
          </tr>
          <tr>
            <td><b>الكاشير:</b> ${inv.cashier || inv.cashier_name || 'كاشير 1'} (نقطة #1)</td>
            <td style="text-align: left;"><b>طريقة الدفع:</b> ${pmDisplay}</td>
          </tr>
          ${(inv.customer_name && inv.customer_name !== 'عميل نقدي') ? `
            <tr>
              <td><b>العميل:</b> ${inv.customer_name}</td>
              <td style="text-align: left;"><b>الهاتف:</b> <span class="bw-mono">${inv.customer_phone || inv.phone || '-'}</span></td>
            </tr>
          ` : ''}
        </table>

        <!-- Delivery Box If Applicable -->
        ${isDelivery ? `
          <div class="bw-delivery-box">
            <div class="bw-delivery-title">🛵 طلب توصيل منزلي (دليفري)</div>
            <table class="bw-meta-table">
              <tr>
                <td><b>هاتف العميل:</b> <span class="bw-mono">${inv.customer_phone || inv.phone || '-'}</span></td>
                <td style="text-align: left;"><b>الطيار:</b> ${inv.delivery_person || 'كابتن التوصيل'}</td>
              </tr>
              ${inv.address ? `
                <tr>
                  <td colspan="2"><b>العنوان:</b> ${inv.address}</td>
                </tr>
              ` : ''}
              <tr>
                <td colspan="2" style="text-align: center; font-weight: bold; padding-top: 3px; border-top: 1px dashed #000;">
                  ${isPrepaid ? '✅ مدفوعة مسبقاً (لا يُحصل أي مبلغ من العميل)' : `⏳ مطلوب تحصيل عند الاستلام: ${netTotal.toFixed(2)} ج.م`}
                </td>
              </tr>
            </table>
          </div>
        ` : ''}

        <div class="bw-divider-solid"></div>

        <!-- Items Table -->
        <table class="bw-items-table">
          <thead>
            <tr>
              <th class="th-num">م</th>
              <th class="th-name">الصنف والبيان</th>
              <th class="th-qty">الكمية</th>
              <th class="th-price">السعر</th>
              <th class="th-total">المجموع</th>
            </tr>
          </thead>
          <tbody>
            ${inv.items && inv.items.map((item, idx) => {
              const rawQty = parseFloat(item.qty) || 1;
              const isWeight = item.unit_type === 'weight' || item.unit === 'كجم' || (rawQty % 1 !== 0);
              let qtyDisplay = '';
              if (isWeight) {
                qtyDisplay = rawQty < 1 ? `${Math.round(rawQty * 1000)} جم` : `${rawQty.toFixed(3)} كجم`;
              } else if (item.is_pack) {
                qtyDisplay = `${Math.round(rawQty)} كرتونة`;
              } else {
                qtyDisplay = `${Math.round(rawQty)} ق`;
              }
              const itemCode = item.local_code || item.code || item.barcode;
              const lineTotal = (parseFloat(item.price) * rawQty).toFixed(2);
              return `
                <tr>
                  <td class="td-num">${idx + 1}</td>
                  <td class="td-name">
                    <div class="item-title">${item.name}</div>
                    ${itemCode ? `<span class="item-code">كود: ${itemCode}</span>` : ''}
                  </td>
                  <td class="td-qty">${qtyDisplay}</td>
                  <td class="td-price">${parseFloat(item.price).toFixed(2)}</td>
                  <td class="td-total">${lineTotal} ج.م</td>
                </tr>
              `;
            }).join('')}
          </tbody>
        </table>

        <!-- Items Count & Quantity Summary -->
        <div class="bw-summary-bar">
          عدد الأصناف: <b>${inv.items ? inv.items.length : 0}</b> صنف  •  إجمالي الكميات والأوزان: <b>${totalQtyCount % 1 === 0 ? totalQtyCount : totalQtyCount.toFixed(3)}</b>
        </div>

        <!-- Totals & Payment Summary Table -->
        <table class="bw-summary-table">
          <tr>
            <td>المجموع الفرعي:</td>
            <td class="bw-val">${subtotalVal.toFixed(2)} ج.م</td>
          </tr>

          ${parseFloat(inv.discount) > 0 ? `
            <tr>
              <td>الخصم الممنوح:</td>
              <td class="bw-val" style="color: #b91c1c;">-${parseFloat(inv.discount).toFixed(2)} ج.م</td>
            </tr>
          ` : ''}

          ${(inv.delivery_fee && parseFloat(inv.delivery_fee) > 0) ? `
            <tr>
              <td>خدمة التوصيل (دليفري):</td>
              <td class="bw-val">+${parseFloat(inv.delivery_fee).toFixed(2)} ج.م</td>
            </tr>
          ` : ''}
        </table>

        <!-- High-Visibility Grand Total Box -->
        <div class="bw-grand-box">
          <span class="bw-grand-label">الإجمالي الصافي النهائي:</span>
          <span class="bw-grand-val">${netTotal.toFixed(2)} ج.م</span>
        </div>

        ${(!isDelivery && paidVal > 0) ? `
          <table class="bw-summary-table" style="margin-top: 3px;">
            <tr>
              <td>المبلغ المدفوع نقدياً:</td>
              <td class="bw-val">${paidVal.toFixed(2)} ج.م</td>
            </tr>
            <tr>
              <td><b>المتبقي (الباقي للعميل):</b></td>
              <td class="bw-val" style="font-size: 13px; font-weight: 900;">${changeVal.toFixed(2)} ج.م</td>
            </tr>
          </table>
        ` : ''}

        ${(inv.payment_method === 'آجل' || inv.payment_method === 'credit') ? `
          <div style="text-align: center; font-weight: bold; font-size: 11px; padding: 4px; background: #fef3c7; border: 1px solid #d97706; border-radius: 4px; margin: 4px 0;">
            ⚠️ حساب آجل على ذمة العميل
          </div>
        ` : ''}

        <!-- Barcode Section -->
        <div class="bw-barcode">
          <svg class="receipt-svg-barcode" data-barcode="${inv.invoice_barcode || `INV-${inv.order_id}`}"></svg>
          <div class="bw-barcode-text">* ${inv.invoice_barcode || `INV-${inv.order_id}`} *</div>
        </div>

        <div class="bw-divider-solid"></div>



        <!-- Receipt Footer -->
        <div class="bw-footer">
          <p class="bw-footer-farewell"><b>${store.receipt_footer || 'شكراً لزيارتكم • نسعد بخدمتكم دائماً ❤️'}</b></p>
          <p style="font-size: 9.5px; color: #444; margin-top: 2px;">نظام كاشير المنزل السوري 2026 • Syrian House POS</p>
        </div>

      </div>
    `;
  }

    renderBarcodes(inv) {
    if (!window.JsBarcode) return;
    try {
      document.querySelectorAll(".receipt-svg-barcode").forEach(el => {
        const code = el.getAttribute('data-barcode') || (inv ? (inv.invoice_barcode || `INV-${inv.order_id}`) : 'INV-0');
        window.JsBarcode(el, code, {
          format: "CODE128",
          width: 1.5,
          height: 36,
          displayValue: false,
          margin: 2
        });
      });
    } catch (e) {
      console.warn('JsBarcode render error:', e);
    }
  }

  showReceiptModal(inv) {
    const modal = document.getElementById('receipt-modal');
    const container = document.getElementById('receipt-view-container');
    const printArea = document.getElementById('receipt-print-area');
    if (!modal || !container) return;

    this.lastInvoice = inv;
    const receiptHTML = this.buildReceiptHTML(inv);

    container.innerHTML = receiptHTML;
    if (printArea) printArea.innerHTML = receiptHTML;

    // Render Barcodes on all SVG elements
    this.renderBarcodes(inv);

    modal.classList.remove('hidden');

    if (window.lucide) window.lucide.createIcons();
  }

  printReceiptDirectly() {
    if (this.isPrinting) return;
    this.isPrinting = true;
    setTimeout(() => { this.isPrinting = false; }, 2000);

    if (!this.lastInvoice) {
      window.print();
      return;
    }
    this.printInvoice(this.lastInvoice);
  }

  buildCloudPrintPayload(invoice) {
    let rawItems = invoice.items || [];
    if (typeof rawItems === 'string') {
      try { rawItems = JSON.parse(rawItems); } catch(e) { rawItems = []; }
    }

    const cleanItems = (Array.isArray(rawItems) ? rawItems : []).map(it => ({
      name: it.name || it.item_name || 'صنف',
      qty: parseFloat(it.qty || it.quantity || 1),
      price: parseFloat(it.price || it.unit_price || 0),
      total: parseFloat(it.total || it.total_price || ((it.qty || 1) * (it.price || 0))),
      unit: it.unit || it.unit_type || '',
      local_code: it.local_code || it.code || it.barcode || '',
      is_pack: !!it.is_pack
    }));

    const store = window.settingsController ? window.settingsController.getStoreInfo() : {
      store_name: 'سوبر ماركت المنزل السوري',
      store_phone: '01000000000',
      store_phone2: '',
      store_address: 'الفرع الرئيسي • شارع الجيش • خدمة التوصيل',
      receipt_sub: 'أشهى المنتجات والمواد الغذائية السورية والشرقية',
      receipt_footer: 'شكراً لزيارتكم • نسعد بخدمتكم دائماً ❤️'
    };

    const isDelivery = invoice.order_type === 'delivery' || invoice.order_type === 'دليفري' || parseFloat(invoice.delivery_fee) > 0 || !!invoice.address;
    const netTotal = parseFloat(invoice.total || invoice.total_price || invoice.net || 0);
    const delivFee = parseFloat(invoice.delivery_fee || 0);
    const discVal = parseFloat(invoice.discount || invoice.discount_amount || 0);
    const itemsSum = cleanItems.reduce((acc, itm) => acc + (parseFloat(itm.price || 0) * parseFloat(itm.qty || 1)), 0);
    const subtotalVal = itemsSum > 0 ? itemsSum : Math.max(0, netTotal - delivFee + discVal);

    return {
      order_id: invoice.order_id || invoice.id || '',
      invoice_barcode: invoice.invoice_barcode || `INV-${invoice.order_id || invoice.id || '000'}`,
      date: invoice.date || invoice.created_at || new Date().toLocaleString('ar-EG'),
      cashier_name: invoice.cashier_name || invoice.cashier || 'كاشير 1',
      customer_name: invoice.customer_name || 'عميل نقدي',
      customer_phone: invoice.customer_phone || invoice.phone || '',
      order_type: isDelivery ? 'دليفري' : 'صالة',
      delivery_person: invoice.delivery_person || '',
      address: invoice.address || '',
      payment_method: invoice.payment_method || 'كاش',
      subtotal: subtotalVal,
      total_price: netTotal,
      discount: discVal,
      delivery_fee: delivFee,
      paid_amount: parseFloat(invoice.paid_amount || 0),
      items: cleanItems,
      store_name: store.store_name,
      store_phone: [store.store_phone, store.store_phone2].filter(Boolean).join(' • ') || '01000000000',
      store_address: store.store_address,
      receipt_sub: store.receipt_sub,
      footer: store.receipt_footer || 'شكراً لزيارتكم • نسعد بخدمتكم دائماً ❤️'
    };
  }

  async printViaCloudPrinter(inv = null) {
    const invoice = inv || this.lastInvoice;
    if (!invoice) {
      window.app?.showToast('لا توجد فاتورة محددة للطباعة', 'warning');
      return;
    }

    window.app?.showToast('جاري إرسال أمر الطباعة لطابعة الكاشير (XP-80C)... 🖨️', 'info');
    const payload = this.buildCloudPrintPayload(invoice);

    try {
      const res = await window.api.pushPrintJob({
        job_type: 'receipt',
        printer_name: 'XP-80C',
        payload: payload
      });

      if (res && res.success) {
        window.app?.showToast('✅ تم إرسال الفاتورة للطابعة! تخرج الورقة الآن من الكاشير 🖨️', 'success');
      } else {
        window.app?.showToast(res.error || 'تعذر إرسال أمر الطباعة لطابعة الكاشير', 'error');
        this.printReceiptDirectly();
      }
    } catch (err) {
      console.warn('Cloud print error:', err);
      window.app?.showToast('خطأ في إرسال أمر الطباعة، جاري الفتح على الموبايل...', 'info');
      this.printReceiptDirectly();
    }
  }

  getReceiptPrintStyles() {
    return `
      @page { size: 80mm auto; margin: 2mm; }
      * { box-sizing: border-box; }
      html, body {
        width: 100%;
        margin: 0;
        padding: 1mm 2mm;
        background: #ffffff !important;
        color: #000000 !important;
        font-family: 'Cairo', -apple-system, BlinkMacSystemFont, 'Segoe UI', Tahoma, Arial, sans-serif;
        direction: rtl;
        text-align: right;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
      }
      .bw-receipt {
        width: 100%;
        max-width: 74mm;
        margin: 0 auto;
        padding: 0;
        background: #fff !important;
        color: #000 !important;
        border: none !important;
        box-shadow: none !important;
      }
      .bw-header { text-align: center; margin-bottom: 6px; }
      .bw-divider-top { border-top: 3px solid #000; margin-bottom: 6px; }
      .bw-title { font-size: 18px; font-weight: 900; margin: 0 0 2px 0; color: #000 !important; }
      .bw-stars { font-size: 11px; letter-spacing: 2px; margin-bottom: 2px; color: #000 !important; }
      .bw-sub { font-size: 10.5px; font-weight: 700; margin-bottom: 2px; color: #000 !important; }
      .bw-info { font-size: 9.5px; margin: 1.5px 0; font-weight: 600; color: #000 !important; }
      .bw-tax-reg { font-size: 9px; font-weight: 600; color: #333 !important; margin-top: 2px; }
      .bw-title-banner {
        background: #000 !important;
        color: #fff !important;
        font-size: 12px;
        font-weight: 900;
        text-align: center;
        padding: 3px 0;
        border-radius: 4px;
        margin: 6px 0;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
      }
      .bw-divider-double { border-top: 2px solid #000; margin: 5px 0; }
      .bw-divider-solid { border-top: 1px solid #000; margin: 5px 0; }
      .bw-divider-dashed { border-top: 1px dashed #000; margin: 5px 0; }
      .bw-meta-table { width: 100%; border-collapse: collapse; font-size: 10px; margin: 3px 0; border: 1px solid #000; border-radius: 4px; }
      .bw-meta-table td { padding: 3px 4px; vertical-align: middle; color: #000 !important; }
      .bw-mono { font-family: 'Courier New', monospace; }
      .bw-delivery-box { border: 1.5px solid #000; border-radius: 6px; padding: 4px 5px; margin: 5px 0; }
      .bw-delivery-title { font-weight: 900; font-size: 11px; text-align: center; border-bottom: 1.5px solid #000; padding-bottom: 2px; margin-bottom: 3px; }
      .bw-items-table { width: 100%; border-collapse: collapse; margin: 5px 0; font-size: 10px; border: 1.5px solid #000; table-layout: fixed; word-wrap: break-word; }
      .bw-items-table thead th { border: 1px solid #000; border-bottom: 2px solid #000; background: #e8e8e8 !important; color: #000 !important; font-weight: 900; padding: 4px 2px; text-align: center; font-size: 9.5px; }
      .bw-items-table tbody td { border: 1px solid #000; padding: 3px 2px; vertical-align: middle; color: #000 !important; }
      .bw-items-table .th-num, .bw-items-table .td-num { width: 7%; text-align: center; font-family: 'Courier New', monospace; font-weight: bold; }
      .bw-items-table .th-name, .bw-items-table .td-name { width: 44%; text-align: right; }
      .bw-items-table .item-title { font-weight: 800; line-height: 1.2; color: #000 !important; font-size: 10px; }
      .bw-items-table .item-code { font-size: 8.5px; color: #444 !important; font-family: 'Courier New', monospace; display: block; }
      .bw-items-table .th-qty, .bw-items-table .td-qty { width: 21%; text-align: center; font-family: 'Courier New', monospace; font-weight: bold; font-size: 9.5px; }
      .bw-items-table .th-price, .bw-items-table .td-price { width: 14%; text-align: center; font-family: 'Courier New', monospace; font-size: 9.5px; }
      .bw-items-table .th-total, .bw-items-table .td-total { width: 14%; text-align: left; font-family: 'Courier New', monospace; font-weight: 900; font-size: 10px; }
      .bw-summary-bar { text-align: center; font-size: 9.5px; padding: 3px 0; border-top: 1px dashed #000; border-bottom: 1px dashed #000; margin: 4px 0; font-weight: 600; }
      .bw-summary-table { width: 100%; border-collapse: collapse; font-size: 10.5px; margin: 4px 0; table-layout: fixed; }
      .bw-summary-table td { padding: 2px 1px; color: #000 !important; }
      .bw-summary-table .bw-val { text-align: left; font-family: 'Courier New', monospace; font-weight: 800; }
      .bw-grand-box {
        border: 2px solid #000;
        background: #e8e8e8 !important;
        padding: 5px 6px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin: 5px 0;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
      }
      .bw-grand-label { font-weight: 900; font-size: 11.5px; color: #000 !important; }
      .bw-grand-val { font-weight: 900; font-size: 15px; font-family: 'Courier New', monospace; color: #000 !important; }
      .bw-barcode { text-align: center; margin: 6px 0 2px 0; display: flex; flex-direction: column; align-items: center; justify-content: center; }
      .bw-barcode svg { max-width: 100%; height: 35px; }
      .bw-barcode-text { font-family: 'Courier New', monospace; font-size: 10px; font-weight: 900; letter-spacing: 1px; color: #000 !important; }
      .bw-terms-box { font-size: 8.5px; line-height: 1.35; margin: 5px 0; padding-top: 3px; color: #000 !important; }
      .bw-terms-box ul { list-style: none; padding: 0; margin: 2px 0; }
      .bw-terms-box li { margin-bottom: 1.5px; }
      .bw-footer { text-align: center; font-size: 9.5px; color: #000 !important; line-height: 1.35; margin-top: 4px; }
      .bw-footer p { margin: 1.5px 0; }
      .bw-footer-farewell { font-size: 11px; font-weight: 800; }
      @media print {
        .no-print { display: none !important; }
      }
    `;
  }
  printInvoice(inv) {
    if (!inv && this.lastInvoice) inv = this.lastInvoice;
    if (!inv) return;

    // 1. Get receipt content (from modal container if already rendered with SVG barcode)
    const container = document.getElementById('receipt-view-container');
    const printArea = document.getElementById('receipt-print-area');
    let receiptContent = (container && container.innerHTML && container.innerHTML.includes('bw-receipt'))
      ? container.innerHTML
      : this.buildReceiptHTML(inv);

    // 2. Always update in-page print area
    if (printArea) {
      printArea.innerHTML = receiptContent;
      this.renderBarcodes(inv);
    }

    // 3. Reliable Iframe Print: position off-screen at left -10000px with opacity 1
    try {
      let printFrame = document.getElementById('receipt-hidden-print-frame');
      if (printFrame) {
        printFrame.remove();
      }
      printFrame = document.createElement('iframe');
      printFrame.id = 'receipt-hidden-print-frame';
      // Notice: full opacity 1, off-screen at left -10000px so Chromium generates full black/white vectors!
      printFrame.setAttribute('style', 'position:fixed; top:0; left:-10000px; width:76mm; height:100vh; border:0; z-index:-9999; pointer-events:none;');
      document.body.appendChild(printFrame);

      const frameDoc = printFrame.contentWindow.document;
      frameDoc.open();
      frameDoc.write(`
        <!DOCTYPE html>
        <html dir="rtl" lang="ar">
        <head>
          <meta charset="UTF-8">
          <title>فاتورة رقم #${inv.order_id}</title>
          <style>
            ${this.getReceiptPrintStyles()}
          </style>
        </head>
        <body>
          ${receiptContent}
        </body>
        </html>
      `);
      frameDoc.close();

      // Trigger print ONCE cleanly after layout paint
      requestAnimationFrame(() => {
        setTimeout(() => {
          try {
            printFrame.contentWindow.focus();
            printFrame.contentWindow.print();
          } catch(frameErr) {
            console.warn('Iframe print error:', frameErr);
          }
        }, 250);
      });

    } catch (e) {
      console.warn('Iframe print initialization error:', e);
    }
  }

  openReceiptInNewWindow() {
    if (!this.lastInvoice) {
      window.app?.showToast('لا توجد فاتورة مفتوحة حالياً', 'warning');
      return;
    }
    const inv = this.lastInvoice;
    const container = document.getElementById('receipt-view-container');
    const content = (container && container.innerHTML && container.innerHTML.includes('bw-receipt'))
      ? container.innerHTML
      : this.buildReceiptHTML(inv);

    const printWin = window.open('', '_blank', 'width=450,height=720');
    if (printWin) {
      printWin.document.open();
      printWin.document.write(`
        <!DOCTYPE html>
        <html dir="rtl" lang="ar">
        <head>
          <meta charset="UTF-8">
          <title>فاتورة رقم #${inv.order_id}</title>
          <style>
            ${this.getReceiptPrintStyles()}
          </style>
        </head>
        <body>
          <div class="no-print" style="text-align: center; margin-bottom: 12px; padding: 8px; background: #f3f4f6; border-radius: 8px;">
            <button onclick="window.print()" style="padding: 10px 24px; font-size: 14px; font-weight: bold; background: #1e1b4b; color: #fff; border: none; border-radius: 8px; cursor: pointer;">
              🖨️ اضغط لطباعة الفاتورة الآن
            </button>
            <p style="font-size: 11px; color: #6b7280; margin-top: 4px;">ستغلق هذه الصفحة تلقائياً بعد إتمام الطباعة</p>
          </div>
          ${content}
          <script>
            setTimeout(function() {
              window.focus();
              window.print();
            }, 300);
          <\/script>
        </body>
        </html>
      `);
      printWin.document.close();
    } else {
      window.app?.showToast('المتصفح حظر فتح النافذة، تم التحويل للطباعة المباشرة', 'info');
      window.print();
    }
  }

  shareReceiptWhatsApp() {
    if (!this.lastInvoice) return;
    const inv = this.lastInvoice;
    const store = window.settingsController ? window.settingsController.getStoreInfo() : { store_name: 'سوبر ماركت المنزل السوري' };
    
    let text = `🧾 *فاتورة شراء - ${store.store_name}*\n`;
    text += `رقم الفاتورة: #${inv.order_id}\n`;
    text += `التاريخ: ${inv.created_at}\n`;
    text += `العميل: ${inv.customer_name || 'عميل نقدي'}\n`;
    text += `---------------------------------\n`;
    
    inv.items.forEach(itm => {
      const isWeight = itm.unit_type === 'weight' || itm.unit === 'كجم';
      const q = isWeight ? (itm.qty < 1 ? `${Math.round(itm.qty * 1000)} جم` : `${parseFloat(itm.qty).toFixed(3)} كجم`) : `${itm.qty} قطعة`;
      text += `▪️ ${itm.name}\n   ${q} × ${parseFloat(itm.price).toFixed(2)} = ${(parseFloat(itm.price) * parseFloat(itm.qty)).toFixed(2)} ج.م\n`;
    });

    text += `---------------------------------\n`;
    if (parseFloat(inv.discount) > 0) {
      text += `الخصم: -${parseFloat(inv.discount).toFixed(2)} ج.م\n`;
    }
    if (parseFloat(inv.payment_fee || 0) > 0) {
      text += `رسوم دفع إلكتروني (${inv.payment_method || 'إلكتروني'}): +${parseFloat(inv.payment_fee).toFixed(2)} ج.م\n`;
    }
    text += `*💰 صافي الإجمالي: ${parseFloat(inv.total).toFixed(2)} ج.م*\n`;
    text += `طريقة الدفع: ${inv.payment_method}\n`;
    text += `\nنتشرف بزيارتكم دائماً 🙏✨`;

    const url = `https://api.whatsapp.com/send?text=${encodeURIComponent(text)}`;
    window.open(url, '_blank');
  }

  /* ==================== RENDER CART TO DOM ==================== */
  render() {
    const listContainer = document.getElementById('cart-items-list');
    const emptyNotice = document.getElementById('cart-empty-notice');
    const subtotalEl = document.getElementById('cart-subtotal-val');
    const discountEl = document.getElementById('cart-discount-val');
    const totalEl = document.getElementById('cart-total-val');
    const mobileTotalEl = document.getElementById('mobile-cart-total-val');
    const badgeEl = document.getElementById('cart-badge-count');
    const mobileBadgeEl = document.getElementById('mobile-cart-badge');

    const total = this.getTotal();
    const count = this.getTotalItemsCount();

    const mobileListContainer = document.getElementById('mobile-cart-drawer-list');
    const fabBadge = document.getElementById('fab-cart-count');
    const fabTotal = document.getElementById('fab-cart-total');
    const centerCartBadge = document.getElementById('center-cart-count');

    // Update Totals (Standard views)
    if (subtotalEl) subtotalEl.textContent = `${this.getSubtotal().toFixed(2)} ج.م`;
    if (discountEl) discountEl.textContent = `-${this.discountAmount.toFixed(2)} ج.م`;
    if (totalEl) totalEl.textContent = `${total.toFixed(2)} ج.م`;
    if (mobileTotalEl) mobileTotalEl.textContent = `${total.toFixed(2)} ج.م`;
    if (badgeEl) badgeEl.textContent = count;
    if (mobileBadgeEl) mobileBadgeEl.textContent = count;
    if (fabBadge) fabBadge.textContent = count;
    if (fabTotal) fabTotal.textContent = `${total.toFixed(2)} ج.م`;
    if (centerCartBadge) {
      const hasDecimals = Math.abs(total - Math.round(total)) >= 0.005;
      const formattedTotal = total.toLocaleString('en-US', {
        minimumFractionDigits: hasDecimals ? 2 : 0,
        maximumFractionDigits: hasDecimals ? 2 : 0
      });
      centerCartBadge.textContent = `${formattedTotal} ج.م`;
      centerCartBadge.setAttribute('aria-label', `مبلغ السلة ${formattedTotal} جنيه`);
    }

    // DreamSoft Elements
    const dsTableBody = document.getElementById('dreamsoft-table-body');
    const dsEmptyNotice = document.getElementById('ds-empty-notice');
    const dsTableBadge = document.getElementById('ds-table-badge-count');
    const ledTotal = document.getElementById('ds-led-total');
    const summarySubtotal = document.getElementById('ds-summary-subtotal');
    const summaryDiscount = document.getElementById('ds-summary-discount');
    const summaryAfterDiscount = document.getElementById('ds-summary-after-discount');
    const ledItemsCount = document.getElementById('ds-led-items-count');
    const ledQtyCount = document.getElementById('ds-led-qty-count');
    const dsInvoiceNum = document.getElementById('ds-invoice-num');
    const dsCustomerName = document.getElementById('ds-customer-name');
    const dsDeliveryFeeDisplay = document.getElementById('ds-delivery-fee-display');
    const dsStatusIndicator = document.getElementById('ds-status-indicator-text');
    const dsOrderTypeSelect = document.getElementById('ds-order-type-select');
    const dsInvoiceLabel = document.getElementById('ds-active-invoice-label');
    const dsOrderType = document.getElementById('ds-order-type-badge');
    const dsEditingBanner = document.getElementById('ds-editing-banner');
    const dsEditingTitle = document.getElementById('ds-editing-title');

    // Update DreamSoft Totals with 3 decimals (0.000) matching DreamSoft exact screenshot
    if (ledTotal) ledTotal.textContent = total.toFixed(3);
    if (summarySubtotal) summarySubtotal.value = this.getSubtotal().toFixed(3);
    if (summaryDiscount) summaryDiscount.value = this.discountAmount.toFixed(3);
    if (summaryAfterDiscount) summaryAfterDiscount.value = total.toFixed(3);

    if (ledItemsCount) ledItemsCount.textContent = this.items.length;
    if (ledQtyCount) {
      const totalPieces = this.items.reduce((sum, item) => sum + (parseFloat(item.qty) || 0), 0);
      ledQtyCount.textContent = Number.isInteger(totalPieces) ? totalPieces : totalPieces.toFixed(2);
    }
    if (dsTableBadge) dsTableBadge.textContent = `${this.items.length} أصناف`;
    this.updateDsChange();

    if (dsDeliveryFeeDisplay) {
      dsDeliveryFeeDisplay.value = this.orderType === 'delivery' ? parseFloat(this.deliveryFee || 0).toFixed(2) : '0.00';
    }

    if (dsStatusIndicator) {
      dsStatusIndicator.textContent = this.orderType === 'delivery' ? 'فاتورة مبيعات : دليفرى' : 'فاتورة مبيعات : نقدى';
    }

    if (dsOrderTypeSelect) {
      dsOrderTypeSelect.value = this.orderType === 'delivery' ? 'delivery' : 'hall';
    }

    if (dsCustomerName) {
      if ('value' in dsCustomerName) dsCustomerName.value = this.customerName || 'عميل نقدي';
      dsCustomerName.textContent = this.customerName || 'عميل نقدي';
    }

    if (dsInvoiceNum) {
      if (this.editingOrderId) {
        dsInvoiceNum.value = this.editingOrderId;
      } else {
        const completed = this.getCompletedOrders();
        const lastId = completed.length > 0 ? (parseInt(completed[0].order_id || completed[0].id) || 13430) : 13430;
        dsInvoiceNum.value = lastId + 1;
      }
    }

    // Update DreamSoft Header Details
    if (this.editingOrderId) {
      if (dsInvoiceLabel) dsInvoiceLabel.textContent = `تعديل أوردر #${this.editingOrderId}`;
      if (dsEditingBanner) dsEditingBanner.classList.remove('hidden');
      if (dsEditingTitle) dsEditingTitle.textContent = `✏️ وضع التعديل: أوردر #${this.editingOrderId} (${this.customerName || 'عميل'})`;
    } else if (this.currentInvoiceNavIndex !== undefined && this.currentInvoiceNavIndex >= 0) {
      const orders = this.getCompletedOrders();
      const cur = orders[this.currentInvoiceNavIndex];
      if (cur && dsInvoiceLabel) {
        dsInvoiceLabel.textContent = `فاتورة سابقة #${cur.order_id || cur.id}`;
      }
      if (dsEditingBanner) dsEditingBanner.classList.add('hidden');
    } else {
      if (dsInvoiceLabel) dsInvoiceLabel.textContent = `فاتورة بيع جديدة`;
      if (dsEditingBanner) dsEditingBanner.classList.add('hidden');
    }

    if (dsOrderType) {
      if (this.orderType === 'delivery') {
        dsOrderType.innerHTML = `<span>🛵 دليفري (${this.deliveryDriver || 'طيار'})</span>`;
        dsOrderType.className = "px-2.5 py-1 rounded-xl bg-purple-50 dark:bg-purple-950/60 text-purple-700 dark:text-purple-400 border border-purple-200 dark:border-purple-800 flex items-center gap-1";
      } else {
        dsOrderType.innerHTML = `<span>🛒 بيع صالة (كاش)</span>`;
        dsOrderType.className = "px-2.5 py-1 rounded-xl bg-emerald-50 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-400 border border-emerald-200 dark:border-emerald-800 flex items-center gap-1";
      }
    }

    // Card Items HTML (For Mobile Drawer & Catalog Panel)
    const itemsHTML = this.items.map(item => {
      const isWeight = item.unit_type === 'weight' || item.unit === 'كجم';
      const step = isWeight ? 0.25 : 1;
      const prevQty = isWeight ? parseFloat((item.qty - step).toFixed(3)) : item.qty - 1;
      const nextQty = isWeight ? parseFloat((item.qty + step).toFixed(3)) : item.qty + 1;
      const gramsVal = Math.round(item.qty * 1000);
      const qtyLabel = isWeight ? (item.qty < 1 ? `${gramsVal} جم` : `${parseFloat(item.qty).toFixed(3)} كجم`) : item.qty;

      return `
        <div class="p-2 sm:p-2.5 bg-gray-50 dark:bg-gray-700/50 rounded-2xl border border-gray-200/90 dark:border-gray-600/70 shadow-2xs flex items-center justify-between gap-2 cart-item-highlight transition">
          <div class="flex-1 min-w-0">
            <h4 class="text-xs sm:text-sm font-bold text-gray-900 dark:text-white truncate" title="${item.name}">${item.name}</h4>
            <div class="flex items-center gap-1.5 mt-0.5 text-[11px] text-gray-500 dark:text-gray-400">
              <button type="button" onclick="window.cart.openEditPriceModal('${item.cart_key || item.product_id}')" class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-lg bg-indigo-50 hover:bg-indigo-100 dark:bg-indigo-950/60 dark:hover:bg-indigo-900 text-indigo-700 dark:text-indigo-300 font-mono font-black text-xs border border-indigo-200/80 dark:border-indigo-800 transition active:scale-95 cursor-pointer shadow-2xs" title="اضغط لتعديل سعر البيع لهذا الصنف">
                <span>${item.price.toFixed(2)} ج.م${isWeight ? '/كجم' : ''}</span>
                <i data-lucide="edit-3" class="w-2.5 h-2.5 opacity-70"></i>
              </button>
              ${item.local_code ? `<span class="px-1.5 py-0.2 bg-gray-200 dark:bg-gray-600 rounded text-[9px] font-mono font-bold">${item.local_code}</span>` : ''}
              ${isWeight ? `<span class="px-1.5 py-0.2 bg-amber-100 dark:bg-amber-950 text-amber-700 dark:text-amber-300 rounded text-[9px] font-bold">⚖️ ${gramsVal} جم</span>` : ''}
              ${item.is_pack ? `<span class="px-1.5 py-0.2 bg-emerald-100 dark:bg-emerald-950 text-emerald-700 dark:text-emerald-300 rounded text-[9px] font-bold">📦 كرتونة (خصم ${item.pack_multiplier || 1})</span>` : ''}
            </div>
          </div>
          <div class="flex items-center gap-1 bg-white dark:bg-gray-800 rounded-xl p-0.5 shrink-0 border border-gray-200 dark:border-gray-600 shadow-2xs">
            <button onclick="window.cart.updateQty('${item.cart_key || item.product_id}', ${prevQty})" class="w-6 h-6 rounded-lg bg-gray-100 hover:bg-gray-200 dark:bg-gray-700 dark:hover:bg-gray-600 text-gray-700 dark:text-gray-200 flex items-center justify-center font-bold text-xs cursor-pointer active:scale-95 transition" title="تقليل">-</button>
            <span onclick="${isWeight ? `window.app.openWeightModalForItem(${item.product_id})` : ''}" class="px-1 text-center font-mono font-bold text-xs text-gray-900 dark:text-white ${isWeight ? 'cursor-pointer hover:text-amber-600 underline' : ''}" title="${isWeight ? `الوزن: ${gramsVal} جم (${parseFloat(item.qty).toFixed(3)} كجم) - اضغط للتعديل بالجرام` : ''}">
              ${qtyLabel}
            </span>
            <button onclick="window.cart.updateQty('${item.cart_key || item.product_id}', ${nextQty})" class="w-6 h-6 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white flex items-center justify-center font-bold text-xs cursor-pointer shadow-2xs active:scale-95 transition" title="زيادة">+</button>
          </div>
          <div class="text-left shrink-0 min-w-[55px]">
            <div class="text-xs sm:text-sm font-black text-indigo-600 dark:text-indigo-400 font-mono">${(item.price * item.qty).toFixed(2)}</div>
            <button onclick="window.cart.removeItem('${item.cart_key || item.product_id}')" class="text-[10px] text-rose-500 hover:text-rose-700 font-bold hover:underline transition cursor-pointer">حذف ✕</button>
          </div>
        </div>
      `;
    }).join('');

    // DreamSoft Table Rows HTML (Ordered and styled to match DreamSoft peach table exactly)
    const tableRowsHTML = this.items.map((item, idx) => {
      const isWeight = item.unit_type === 'weight' || item.unit === 'كجم';
      const step = isWeight ? 0.25 : 1;
      const prevQty = isWeight ? parseFloat((item.qty - step).toFixed(3)) : item.qty - 1;
      const nextQty = isWeight ? parseFloat((item.qty + step).toFixed(3)) : item.qty + 1;
      const gramsVal = Math.round(item.qty * 1000);
      const qtyLabel = isWeight ? (item.qty < 1 ? `${gramsVal} جم` : `${parseFloat(item.qty).toFixed(3)} كجم`) : item.qty;
      const lineTotal = (item.price * item.qty).toFixed(3);
      const itemCode = item.local_code || item.barcode || item.product_id;

      return `
        <tr class="transition">
          <td class="text-center font-bold font-mono text-[#6E6561] dark:text-gray-400 py-1.5 px-1 text-[11px]">${idx + 1}</td>
          <td class="font-mono font-bold text-[#4A4240] dark:text-gray-300 py-1.5 px-2 text-[11px] truncate max-w-[95px]" title="${itemCode}">${itemCode}</td>
          <td class="py-1.5 px-2">
            <div class="font-bold text-[#231F20] dark:text-white leading-tight truncate max-w-xs text-xs" title="${item.name}">${item.name}</div>
            ${isWeight ? `<span class="inline-block mt-0.5 px-1.5 py-0.5 rounded bg-[#FBF6EA] dark:bg-amber-900/50 text-[#8A6719] dark:text-amber-300 border border-[#E6D9B8] dark:border-amber-700/50 text-[9px] font-bold">وزن: ${gramsVal} جم</span>` : ''}
            ${item.is_pack ? `<span class="inline-block mt-0.5 px-1.5 py-0.5 rounded bg-emerald-50 dark:bg-emerald-900/40 text-emerald-700 dark:text-emerald-300 text-[9px] font-bold">كرتونة</span>` : ''}
          </td>
          <td class="text-center py-1.5 px-1">
            <div class="inline-flex items-center gap-1 bg-[#F7F5F2] dark:bg-[#151313] p-0.5 rounded-lg border border-[#E2DDD5] dark:border-white/15">
              <button type="button" onclick="window.cart?.updateQty('${item.cart_key || item.product_id}', ${prevQty})" class="w-5 h-5 rounded bg-white dark:bg-white/10 hover:bg-[#E2DDD5] dark:hover:bg-white/20 text-[#231F20] dark:text-white flex items-center justify-center font-bold text-xs cursor-pointer active:scale-95 transition">-</button>
              <span onclick="${isWeight ? `window.app?.openWeightModalForItem(${item.product_id})` : ''}" class="px-1.5 min-w-[38px] text-center font-mono font-bold text-[11px] whitespace-nowrap text-[#231F20] dark:text-white ${isWeight ? 'cursor-pointer hover:text-[#B92B2F] dark:hover:text-[#EFCC7A] underline' : ''}" title="${isWeight ? 'اضغط لتعديل الوزن بالجرام' : ''}">
                ${qtyLabel}
              </span>
              <button type="button" onclick="window.cart?.updateQty('${item.cart_key || item.product_id}', ${nextQty})" class="w-5 h-5 rounded bg-[#231F20] dark:bg-[#B92B2F] hover:bg-[#B92B2F] dark:hover:bg-[#982025] text-white flex items-center justify-center font-bold text-xs cursor-pointer active:scale-95 transition">+</button>
            </div>
          </td>
          <td class="text-center font-bold text-[#4A4240] dark:text-gray-300 py-1.5 px-1 text-[11px] whitespace-nowrap">${item.unit || (isWeight ? 'كجم' : 'قطعة')}</td>
          <td class="text-center py-1.5 px-1">
            <button type="button" onclick="window.cart?.openEditPriceModal('${item.cart_key || item.product_id}')" class="px-2 py-0.5 rounded-md bg-[#F7F5F2] dark:bg-[#151313] hover:bg-[#EFECE6] dark:hover:bg-white/15 text-[#231F20] dark:text-white font-mono font-bold text-xs border border-[#DCD5CB] dark:border-white/15 transition cursor-pointer whitespace-nowrap" title="تعديل السعر (F3)">
              <span>${item.price.toFixed(2)}</span>
            </button>
          </td>
          <td class="text-center font-mono text-[#6E6561] dark:text-gray-400 font-bold py-1.5 px-1 text-[11px]">0.000</td>
          <td class="text-center font-mono font-black text-xs text-[#B92B2F] dark:text-[#EFCC7A] py-1.5 px-1 whitespace-nowrap">${lineTotal}</td>
          <td class="text-center py-1.5 px-1">
            <button type="button" onclick="window.cart?.removeItem('${item.cart_key || item.product_id}')" class="p-1 rounded-md text-[#B92B2F] dark:text-rose-400 hover:bg-[#FBF1F1] dark:hover:bg-rose-950/60 transition cursor-pointer" title="حذف هذا الصنف">
              <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
            </button>
          </td>
        </tr>
      `;
    }).join('');

    // Empty state handling
    if (this.items.length === 0) {
      if (emptyNotice) emptyNotice.classList.remove('hidden');
      if (listContainer) listContainer.innerHTML = '';
      if (mobileListContainer) mobileListContainer.innerHTML = '<p class="text-xs text-gray-400 text-center py-6">السلة فارغة</p>';
      if (dsTableBody) dsTableBody.innerHTML = '';
      if (dsEmptyNotice) dsEmptyNotice.classList.remove('hidden');

      this.updateEditingBanners();
      if (window.lucide) window.lucide.createIcons();
      this.saveToStorage();
      return;
    }

    if (emptyNotice) emptyNotice.classList.add('hidden');
    if (listContainer) listContainer.innerHTML = itemsHTML;
    if (mobileListContainer) mobileListContainer.innerHTML = itemsHTML;
    if (dsTableBody) dsTableBody.innerHTML = tableRowsHTML;
    if (dsEmptyNotice) dsEmptyNotice.classList.add('hidden');

    this.updateEditingBanners();
    if (window.lucide) window.lucide.createIcons();
    this.saveToStorage();
  }

  updateEditingBanners() {
    const deskBanner = document.getElementById('cart-editing-banner');
    const mobBanner = document.getElementById('mobile-cart-editing-banner');
    const deskTitle = document.getElementById('cart-editing-title');
    const mobTitle = document.getElementById('mobile-cart-editing-title');
    const btnProceed = document.getElementById('btn-proceed-checkout');
    const btnMobCheckout = document.getElementById('btn-mobile-checkout');
    const dsSaveBtn = document.getElementById('ds-btn-save-print');

    if (this.editingOrderId) {
      const bannerText = `✏️ وضع التعديل: أوردر #${this.editingOrderId} (${this.customerName || 'عميل'})`;
      if (deskBanner) deskBanner.classList.remove('hidden');
      if (mobBanner) mobBanner.classList.remove('hidden');
      if (deskTitle) deskTitle.textContent = bannerText;
      if (mobTitle) mobTitle.textContent = bannerText;

      if (btnProceed) {
        btnProceed.innerHTML = `<i data-lucide="save" class="w-4 h-4"></i><span>💾 حفظ تعديلات الأوردر #${this.editingOrderId}</span>`;
        btnProceed.className = "w-full py-3 rounded-2xl bg-emerald-600 hover:bg-emerald-700 text-white font-black text-xs sm:text-sm shadow-md shadow-emerald-600/30 flex items-center justify-center gap-2 transition transform active:scale-98 cursor-pointer";
      }
      if (btnMobCheckout) {
        btnMobCheckout.innerHTML = `<i data-lucide="save" class="w-4 h-4"></i><span>💾 حفظ تعديلات الأوردر #${this.editingOrderId}</span>`;
        btnMobCheckout.className = "w-full py-3.5 rounded-2xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-sm shadow-lg shadow-emerald-600/30 mt-3 flex items-center justify-center gap-2 transition";
      }
      if (dsSaveBtn) {
        dsSaveBtn.innerHTML = `<div class="flex items-center gap-2"><i data-lucide="save" class="w-4 h-4"></i><span>حفظ تعديلات الأوردر #${this.editingOrderId}</span></div><kbd class="px-2 py-0.5 rounded-lg bg-emerald-900/80 text-emerald-100 font-mono text-xs font-bold border border-emerald-400/30">F5</kbd>`;
      }
    } else {
      if (deskBanner) deskBanner.classList.add('hidden');
      if (mobBanner) mobBanner.classList.add('hidden');
      if (btnProceed) {
        btnProceed.innerHTML = `<i data-lucide="credit-card" class="w-4 h-4"></i><span>طرق دفع وتفاصيل أخرى (دليفري/آجل)</span>`;
        btnProceed.className = "w-full py-3 rounded-2xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs sm:text-sm shadow-md shadow-indigo-600/20 flex items-center justify-center gap-2 transition transform active:scale-98 cursor-pointer";
      }
      if (btnMobCheckout) {
        btnMobCheckout.innerHTML = `<span>متابعة الدفع</span>`;
        btnMobCheckout.className = "w-full py-3.5 rounded-2xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-sm shadow-lg shadow-indigo-600/30 mt-3 flex items-center justify-center gap-2 transition";
      }
      if (dsSaveBtn) {
        dsSaveBtn.innerHTML = `<div class="flex items-center gap-2"><i data-lucide="printer" class="w-4 h-4"></i><span>حفظ وطباعة الإيصال</span></div><kbd class="px-2 py-0.5 rounded-lg bg-emerald-900/80 text-emerald-100 font-mono text-xs font-bold border border-emerald-400/30">F5</kbd>`;
      }
    }
  }

  /* ==================== DREAMSOFT CASHIER HELPERS ==================== */
  updateDsChange() {
    const paidInput = document.getElementById('ds-cash-paid-input');
    const changeEl = document.getElementById('ds-led-change');
    if (!changeEl) return;

    const total = this.getTotal();
    const rawVal = paidInput ? paidInput.value.trim() : '';
    const paid = rawVal ? parseFloat(rawVal) : 0;
    this.paidAmount = paid;

    if (paid === 0) {
      changeEl.textContent = '0.00';
      changeEl.className = 'text-sm font-black font-mono text-[#231F20] dark:text-white';
      return;
    }

    const change = paid - total;
    if (change >= 0) {
      changeEl.textContent = change.toFixed(2);
      changeEl.className = 'text-sm font-black font-mono text-emerald-700 dark:text-emerald-400';
    } else {
      changeEl.textContent = `متبقي: ${Math.abs(change).toFixed(2)}`;
      changeEl.className = 'text-xs font-black font-mono text-[#B92B2F] dark:text-rose-400';
    }
  }

  setDsExactCash() {
    const total = this.getTotal();
    const paidInput = document.getElementById('ds-cash-paid-input');
    if (paidInput) {
      paidInput.value = total.toFixed(2);
    }
    this.updateDsChange();
  }

  addDsCash(amount) {
    const paidInput = document.getElementById('ds-cash-paid-input');
    if (!paidInput) return;
    const current = parseFloat(paidInput.value || 0) || 0;
    paidInput.value = (current + amount).toFixed(2);
    this.updateDsChange();
  }

  editLastItemPrice() {
    if (!this.items || this.items.length === 0) {
      window.app?.showToast('لا توجد أصناف في الفاتورة الحالية لتعديلها', 'warning');
      return;
    }
    const lastItem = this.items[this.items.length - 1];
    this.openEditPriceModal(lastItem.cart_key || lastItem.product_id);
  }

  /* ==================== CASHIER INVOICE NAVIGATION TOOLBAR ==================== */
  getCompletedOrders() {
    try {
      return JSON.parse(localStorage.getItem('pos_completed_orders') || '[]');
    } catch(e) {
      return [];
    }
  }

  async syncCompletedOrdersFromCloud() {
    try {
      if (!window.api || !window.api.getCompletedOrders) return this.getCompletedOrders();
      const res = await window.api.getCompletedOrders(100);
      if (res && res.success && Array.isArray(res.orders) && res.orders.length > 0) {
        const local = this.getCompletedOrders();
        const map = new Map();
        res.orders.forEach(o => map.set(String(o.order_id || o.id), o));
        local.forEach(o => {
          const id = String(o.order_id || o.id);
          if (!map.has(id)) map.set(id, o);
        });
        const merged = Array.from(map.values()).sort((a, b) => {
          const idA = parseInt(a.order_id || a.id || 0);
          const idB = parseInt(b.order_id || b.id || 0);
          return idB - idA;
        });
        localStorage.setItem('pos_completed_orders', JSON.stringify(merged.slice(0, 200)));
        if (!this.lastInvoice && merged.length > 0) {
          this.lastInvoice = merged[0];
        }
        return merged;
      }
    } catch(e) {
      console.warn('Orders cloud sync error:', e);
    }
    return this.getCompletedOrders();
  }

  async navigateInvoice(step) {
    let orders = this.getCompletedOrders();
    if (!orders || orders.length === 0) {
      window.app?.showLoading(true, 'جاري مزامنة الفواتير من السحابة...');
      orders = await this.syncCompletedOrdersFromCloud();
      window.app?.showLoading(false);
    }

    if (!orders || orders.length === 0) {
      window.app?.showToast('لا توجد فواتير سابقة مسجلة على هذا الجهاز أو السيرفر', 'info');
      return;
    }

    if (this.currentInvoiceNavIndex === undefined || this.currentInvoiceNavIndex === null) {
      this.currentInvoiceNavIndex = -1;
    }

    let newIndex = this.currentInvoiceNavIndex;

    if (step < 0) {
      // رجوع: go older (0 is latest, 1 is older, 2 is older...)
      if (newIndex === -1) {
        newIndex = 0;
      } else if (newIndex < orders.length - 1) {
        newIndex++;
      } else {
        window.app?.showToast('وصلت لأقدم فاتورة مسجلة', 'info');
        return;
      }
    } else {
      // تقدم: go newer
      if (newIndex > 0) {
        newIndex--;
      } else if (newIndex === 0) {
        this.newSale();
        window.app?.showToast('عدت لشاشة الفاتورة الجديدة', 'info');
        return;
      } else {
        window.app?.showToast('أنت بالفعل في شاشة الفاتورة الجديدة', 'info');
        return;
      }
    }

    this.currentInvoiceNavIndex = newIndex;
    const invoice = orders[newIndex];
    if (invoice) {
      this.lastInvoice = invoice;
      window.app?.showToast(`فاتورة #${invoice.order_id} (${newIndex + 1} من ${orders.length}) 🧾`, 'info');
      this.showReceiptModal(invoice);
    }
  }

  printCurrentOrLast() {
    let inv = this.lastInvoice;
    if (!inv) {
      const orders = this.getCompletedOrders();
      if (orders && orders.length > 0) inv = orders[0];
    }

    if (!inv) {
      window.app?.showToast('لا توجد فاتورة لطباعتها', 'warning');
      return;
    }

    window.app?.showToast(`جاري طباعة فاتورة #${inv.order_id}... 🖨️`, 'info');
    this.printInvoice(inv);
  }

  newSale() {
    this.currentInvoiceNavIndex = -1;
    const receiptModal = document.getElementById('receipt-modal');
    if (receiptModal) receiptModal.classList.add('hidden');

    this.clearCart();
    const searchInput = document.getElementById('product-search-input');
    if (searchInput) searchInput.focus();

    window.app?.showToast('جاهز لفاتورة بيع جديدة ➕', 'success');
  }

  /* ==================== EDIT SELLING PRICE DURING SALE (تعديل سعر البيع أثناء البيع) ==================== */
  openEditPriceModal(cartKey) {
    const item = this.items.find(i => String(i.cart_key || i.product_id) === String(cartKey));
    if (!item) return;

    this.editingPriceItemKey = cartKey;
    const modal = document.getElementById('cart-edit-price-modal');
    const nameEl = document.getElementById('edit-price-prod-name');
    const currentLabel = document.getElementById('edit-price-current-label');
    const input = document.getElementById('cart-edit-price-input');
    const permCheckbox = document.getElementById('edit-price-save-permanent');

    if (nameEl) nameEl.textContent = item.name;
    const isWeight = item.unit_type === 'weight' || item.unit === 'كجم';
    if (currentLabel) {
      currentLabel.textContent = `السعر الحالي: ${item.price.toFixed(2)} ج.م ${isWeight ? '(لكل كجم)' : ''}`;
    }
    if (input) {
      input.value = item.price.toFixed(2);
    }
    if (permCheckbox) permCheckbox.checked = true;

    this.onEditPriceChanged();

    if (modal) {
      modal.classList.remove('hidden');
      modal.classList.add('flex');
    }
    setTimeout(() => {
      input?.focus();
      input?.select();
    }, 50);

    if (window.lucide) window.lucide.createIcons();
  }

  closeEditPriceModal() {
    const modal = document.getElementById('cart-edit-price-modal');
    if (modal) {
      modal.classList.add('hidden');
      modal.classList.remove('flex');
    }
    this.editingPriceItemKey = null;
  }

  onEditPriceChanged() {
    const input = document.getElementById('cart-edit-price-input');
    const formulaEl = document.getElementById('edit-price-calc-formula');
    const totalEl = document.getElementById('edit-price-calc-total');

    const item = this.items.find(i => String(i.cart_key || i.product_id) === String(this.editingPriceItemKey));
    if (!item) return;

    const newPrice = Math.max(0, parseFloat(input?.value || 0));
    const qty = parseFloat(item.qty || 1);
    const subtotal = qty * newPrice;

    const isWeight = item.unit_type === 'weight' || item.unit === 'كجم';
    const qtyStr = isWeight ? `${qty.toFixed(3)} كجم` : `${qty}`;

    if (formulaEl) {
      formulaEl.textContent = `${qtyStr} × ${newPrice.toFixed(2)} ج.م`;
    }
    if (totalEl) {
      totalEl.textContent = `${subtotal.toFixed(2)} ج.م`;
    }
  }

  applyPriceIncrement(increment) {
    const input = document.getElementById('cart-edit-price-input');
    if (!input) return;
    const current = Math.max(0, parseFloat(input.value || 0));
    input.value = (current + increment).toFixed(2);
    this.onEditPriceChanged();
  }

  async confirmEditPrice() {
    const input = document.getElementById('cart-edit-price-input');
    const permCheckbox = document.getElementById('edit-price-save-permanent');
    const newPrice = Math.max(0, parseFloat(input?.value || 0));

    if (newPrice <= 0) {
      window.app?.showToast('يرجى إدخال سعر بيع صحيح أكبر من 0', 'error');
      return;
    }

    const item = this.items.find(i => String(i.cart_key || i.product_id) === String(this.editingPriceItemKey));
    if (!item) {
      this.closeEditPriceModal();
      return;
    }

    item.price = newPrice;
    this.saveToStorage();
    this.render();

    const savePermanent = permCheckbox ? permCheckbox.checked : true;
    this.closeEditPriceModal();

    if (savePermanent) {
      try {
        // 1. Update in local catalog memory immediately
        if (window.app && Array.isArray(window.app.products)) {
          const prod = window.app.products.find(p => p.id === item.product_id || (item.local_code && String(p.local_code) === String(item.local_code)));
          if (prod) {
            prod.price = newPrice;
            window.app.renderProducts();
          }
        }

        // 2. Call API to update database and queue for DreamSoft
        const res = await window.api.updateProductPrice(item.product_id, newPrice, item.local_code || '');
        if (res && res.success) {
          window.app?.showToast(`✅ تم تعديل سعر ${item.name} إلى ${newPrice.toFixed(2)} ج.م وتثبيته في النظام`, 'success');
        }
      } catch (err) {
        console.warn('Permanent price save warning:', err);
        window.app?.showToast(`تم تعديل السعر في الفاتورة الحالية فقط (${newPrice.toFixed(2)} ج.م)`, 'info');
      }
    } else {
      window.app?.showToast(`تم تعديل سعر ${item.name} لهذه الفاتورة (${newPrice.toFixed(2)} ج.م)`, 'info');
    }
  }

  // ==================== TEMPORARY / HELD INVOICES MANAGEMENT ====================
  showTempInvoicesModal() {
    const modal = document.getElementById('temp-invoices-modal');
    if (!modal) return;
    modal.classList.remove('hidden');
    if (window.lucide) window.lucide.createIcons();
    this.loadTempInvoices();
  }

  closeTempInvoicesModal() {
    const modal = document.getElementById('temp-invoices-modal');
    if (modal) modal.classList.add('hidden');
  }

  async loadTempInvoices() {
    const container = document.getElementById('temp-invoices-list');
    const badge = document.getElementById('temp-modal-count-badge');
    const headerBadge = document.getElementById('temp-invoices-badge');
    if (!container) return;

    container.innerHTML = `
      <div class="text-center py-10 text-gray-400">
        <i data-lucide="loader-2" class="w-8 h-8 animate-spin mx-auto mb-2 text-amber-500"></i>
        <p class="text-xs font-bold">جاري جلب الفواتير المؤقتة والمعلقة...</p>
      </div>
    `;
    if (window.lucide) window.lucide.createIcons();

    try {
      const res = await window.api.getTempInvoices();
      let orders = (res && res.success && Array.isArray(res.orders)) ? res.orders : [];

      // Also incorporate locally held carts if any
      const heldCarts = JSON.parse(localStorage.getItem('pos_held_carts') || '[]');
      
      const totalCount = orders.length + heldCarts.length;
      if (badge) badge.textContent = `${totalCount} فواتير`;
      if (headerBadge) {
        headerBadge.textContent = totalCount;
        if (totalCount > 0) headerBadge.classList.remove('hidden');
        else headerBadge.classList.add('hidden');
      }

      if (totalCount === 0) {
        container.innerHTML = `
          <div class="text-center py-12 text-gray-400 bg-gray-50 dark:bg-gray-800/50 rounded-2xl border border-dashed border-gray-200 dark:border-gray-700">
            <i data-lucide="clipboard-check" class="w-12 h-12 mx-auto mb-3 text-emerald-500 opacity-60"></i>
            <h4 class="text-sm font-bold text-gray-700 dark:text-gray-300">لا توجد فواتير مؤقتة أو معلقة حالياً</h4>
            <p class="text-xs text-gray-400 mt-1">جميع الأوردرات مسددة ومرحلة للنظام الأساسي بنجاح ✨</p>
          </div>
        `;
        if (window.lucide) window.lucide.createIcons();
        return;
      }

      let html = '';

      // 1. Local held carts (مسودات السلة)
      if (heldCarts.length > 0) {
        heldCarts.forEach((hc, idx) => {
          const itemsCount = (hc.items || []).reduce((sum, it) => sum + (it.qty || 1), 0);
          const totalVal = (hc.items || []).reduce((sum, it) => sum + ((it.price || 0) * (it.qty || 1)), 0);
          html += `
            <div class="p-4 rounded-2xl border border-amber-300 dark:border-amber-700/60 bg-amber-50/40 dark:bg-amber-950/20 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 shadow-xs">
              <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-xl bg-amber-500/15 text-amber-600 flex items-center justify-center shrink-0">
                  <i data-lucide="pause-circle" class="w-5 h-5"></i>
                </div>
                <div>
                  <div class="flex items-center gap-2">
                    <span class="px-2 py-0.5 rounded-md bg-amber-200 dark:bg-amber-900 text-amber-900 dark:text-amber-200 text-[10px] font-bold">مسودة معلقة</span>
                    <span class="text-xs font-bold text-gray-900 dark:text-white">${hc.name || `مسودة #${idx + 1}`}</span>
                  </div>
                  <p class="text-[11px] text-gray-500 mt-0.5">${itemsCount} أصناف • إجمالي: <strong class="text-amber-700 dark:text-amber-400 font-mono">${totalVal.toFixed(2)} ج.م</strong></p>
                </div>
              </div>
              <div class="flex items-center gap-2 self-end sm:self-center">
                <button onclick="window.cart?.restoreHeldCart(${idx})" class="px-3 py-1.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-xs font-bold transition flex items-center gap-1 shadow-xs">
                  <i data-lucide="arrow-down-left" class="w-3.5 h-3.5"></i>
                  <span>استرجاع للسلة</span>
                </button>
                <button onclick="window.cart?.deleteHeldCart(${idx})" class="p-1.5 rounded-xl bg-rose-50 text-rose-600 hover:bg-rose-100 transition" title="حذف المسودة">
                  <i data-lucide="trash-2" class="w-4 h-4"></i>
                </button>
              </div>
            </div>
          `;
        });
      }

      // 2. Active Cloud & DreamSoft Temp Invoices (فواتير معلقة ودليفري)
      orders.forEach(ord => {
        const orderId = ord.id || ord.sales_code;
        const isDreamSoft = ord.source === 'dreamsoft';
        const custName = ord.customer_name || (isDreamSoft ? (ord.notes || 'فاتورة معلقة') : 'عميل دليفري');
        const custPhone = ord.customer_phone || '';
        const driverName = ord.driver_name || '';
        const netItems = (parseFloat(ord.net_items_price) || 0).toFixed(2);
        const fee = (parseFloat(ord.delivery_fee) || 0).toFixed(2);
        const total = (parseFloat(ord.total_price) || 0).toFixed(2);
        const isWithDriver = driverName && driverName !== 'بدون طيار' && driverName.trim() !== '';
        const itemsList = Array.isArray(ord.items) ? ord.items.map(it => `${it.qty || it.quantity || 1}× ${it.name || it.product_name || 'صنف'}`).join(' • ') : '';

        html += `
          <div class="p-4 rounded-2xl border ${isDreamSoft ? 'border-purple-200 dark:border-purple-800/60 bg-purple-50/20 dark:bg-purple-950/10' : 'border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800'} flex flex-col gap-3 shadow-xs hover:border-amber-300 dark:hover:border-amber-700 transition">
            <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-2 border-b border-gray-100 dark:border-gray-700/60 pb-2.5">
              <div class="flex items-center gap-2 flex-wrap">
                <span class="font-mono font-black text-xs px-2 py-0.5 rounded-lg ${isDreamSoft ? 'bg-purple-100 dark:bg-purple-900 text-purple-800 dark:text-purple-200' : 'bg-gray-100 dark:bg-gray-700 text-gray-800 dark:text-gray-200'}">
                  #${ord.invoice_number || orderId}
                </span>
                ${isDreamSoft ? `<span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-purple-100 dark:bg-purple-900/60 text-purple-700 dark:text-purple-300">💻 دريم سوفت معلقة</span>` : ''}
                <span class="text-xs font-bold text-gray-900 dark:text-white">${custName}</span>
                ${custPhone ? `<span class="text-[11px] text-gray-400 font-mono">(${custPhone})</span>` : ''}
                ${isWithDriver ? `
                  <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-50 dark:bg-indigo-950 text-indigo-600 dark:text-indigo-400 border border-indigo-200 dark:border-indigo-800">
                    🛵 طيار: ${driverName}
                  </span>
                ` : ''}
                ${ord.notes && ord.notes !== custName ? `<span class="text-[11px] text-amber-700 dark:text-amber-400 font-semibold bg-amber-50 dark:bg-amber-950/40 px-2 py-0.5 rounded-md">📝 ${ord.notes}</span>` : ''}
                <span class="text-[10px] text-gray-400 font-mono">${ord.created_at || ''}</span>
              </div>
              <div class="text-left shrink-0">
                <span class="text-xs text-gray-400">الإجمالي: </span>
                <span class="text-sm font-black font-mono text-emerald-600 dark:text-emerald-400">${netItems} ج.م</span>
                ${parseFloat(fee) > 0 ? `<span class="text-[10px] text-gray-400 font-mono mr-1">(+${fee} توصيل)</span>` : ''}
              </div>
            </div>

            ${itemsList ? `
              <div class="text-[11px] text-gray-600 dark:text-gray-300 bg-gray-50 dark:bg-gray-700/30 p-2.5 rounded-xl border border-gray-100 dark:border-gray-700/40">
                <span class="font-bold text-gray-800 dark:text-gray-200">الأصناف (${ord.items_count || (ord.items || []).length}): </span>${itemsList}
              </div>
            ` : ''}

            <div class="flex items-center justify-between gap-2 pt-1 flex-wrap">
              <span class="text-[11px] text-gray-400">${isDreamSoft ? 'فاتورة محفوظة في دريم سوفت بالكمبيوتر' : 'أوردر دليفري معلق مع الطيار'}</span>
              <div class="flex items-center gap-1.5 ms-auto">
                <button onclick="window.cart?.loadTempOrderToCart('${ord.invoice_number || orderId}', '${ord.source || ''}')" class="px-3 py-1.5 rounded-xl bg-purple-600 hover:bg-purple-700 text-white text-xs font-bold transition flex items-center gap-1 shadow-xs">
                  <i data-lucide="shopping-bag" class="w-3.5 h-3.5"></i>
                  <span>تعديل بالسلة / فتح</span>
                </button>
                <button onclick="window.cart?.settleTempInvoiceQuick(${orderId}, '${custName.replace(/'/g, "\\'")}', ${total})" class="px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition flex items-center gap-1 shadow-xs">
                  <i data-lucide="check" class="w-3.5 h-3.5"></i>
                  <span>محاسبة وتقفيل</span>
                </button>
                <button onclick="window.cart?.printTempInvoiceQuick(${orderId})" class="p-1.5 rounded-xl bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-300 hover:bg-gray-200 transition" title="طباعة بون">
                  <i data-lucide="printer" class="w-4 h-4"></i>
                </button>
              </div>
            </div>
          </div>
        `;
      });

      container.innerHTML = html;
      if (window.lucide) window.lucide.createIcons();
    } catch (e) {
      console.warn('Error loading temp invoices:', e);
      container.innerHTML = `
        <div class="text-center py-8 text-rose-500">
          <p class="text-xs font-bold">حدث خطأ أثناء تحميل الفواتير المؤقتة: ${e.message || e}</p>
        </div>
      `;
    }
  }

  async settleTempInvoiceQuick(orderId, custName, amount) {
    if (!confirm(`هل أنت متأكد من تقفيل الفاتورة المؤقتة #${orderId} للعميل (${custName}) بمبلغ ${amount} ج.م؟`)) {
      return;
    }
    window.app?.showLoading(true, 'جاري تقفيل الفاتورة وترحيلها للكاشير...');
    try {
      const res = await window.api.settleDeliveryOrder(orderId, 'كاشير المحل', 'تقفيل فاتورة مؤقتة');
      window.app?.showLoading(false);
      if (res && res.success) {
        window.app?.showToast(`✅ تم تقفيل الفاتورة #${orderId} بنجاح وترحيلها للكاشير`, 'success');
        this.loadTempInvoices();
      } else {
        window.app?.showToast(res.error || 'فشل التقفيل', 'error');
      }
    } catch (e) {
      window.app?.showLoading(false);
      window.app?.showToast('خطأ أثناء تقفيل الفاتورة', 'error');
    }
  }

  async loadTempOrderToCart(orderId, source = '') {
    window.app?.showLoading(true, 'جاري استرجاع أصناف الفاتورة للسلة...');
    try {
      const res = await window.api.get('get_order_details', { order_id: orderId, source: source });
      window.app?.showLoading(false);
      if (res && res.success && res.order && Array.isArray(res.order.items)) {
        if (this.items.length > 0 && !confirm('السلة الحالية بها أصناف، هل تريد استبدالها بأصناف الفاتورة المؤقتة؟')) {
          return;
        }
        this.items = [];
        res.order.items.forEach(it => {
          this.items.push({
            id: it.product_id || it.id,
            product_id: it.product_id || it.id,
            name: it.product_name || it.name,
            price: parseFloat(it.unit_price || it.price || 0),
            qty: parseFloat(it.quantity || it.qty || 1),
            barcode: it.barcode || '',
            local_code: it.local_code || '',
            is_scale: it.is_scale || false
          });
        });
        this.saveToStorage();
        this.render();
        this.closeTempInvoicesModal();
        window.app?.switchView('pos');
        window.app?.showToast(`تم استرجاع أصناف الفاتورة #${orderId} في السلة بنجاح 🛒`, 'success');
      } else {
        window.app?.showToast('لم يتم العثور على تفاصيل الأصناف', 'warning');
      }
    } catch (e) {
      window.app?.showLoading(false);
      window.app?.showToast('خطأ أثناء استرجاع الأصناف', 'error');
    }
  }

  async printTempInvoiceQuick(orderId) {
    try {
      const res = await window.api.get('get_order_details', { order_id: orderId });
      if (res && res.success && res.order) {
        this.printInvoice(res.order);
      }
    } catch (e) {
      window.app?.showToast('خطأ في الطباعة', 'error');
    }
  }

  // ==================== ORDER EDITING SUITE ====================
  async loadOrderForEditing(orderId) {
    if (!orderId) return;
    const cleanId = String(orderId).replace(/[^0-9]/g, '');
    
    window.app?.showLoading(true, `جاري تحميل الأوردر #${cleanId} للتعديل بالسلة...`);
    try {
      const res = await window.api.getOrderDetails(orderId);
      window.app?.showLoading(false);
      
      if (!res || !res.success || !res.order) {
        window.app?.showToast(res?.error || 'تعذر تحميل بيانات الأوردر للتعديل', 'warning');
        return;
      }
      
      const ord = res.order;
      
      // Confirm if current cart has items
      if (this.items.length > 0 && !confirm(`السلة الحالية بها أصناف، هل تريد استبدالها بأصناف الأوردر #${cleanId} للتعديل؟`)) {
        return;
      }
      
      // Close other modals
      document.getElementById('order-details-modal')?.classList.add('hidden');
      window.deliverySettlementController?.closeSettleModal();
      
      // Set editing state
      this.editingOrderId = ord.id || cleanId;
      this.editingOrderData = ord;
      
      // Clear and populate items
      this.items = [];
      const rawItems = Array.isArray(ord.items) ? ord.items : [];
      rawItems.forEach(it => {
        const prodId = it.product_id || it.id || 0;
        const p = parseFloat(it.price || it.unit_price || 0);
        const q = parseFloat(it.qty || it.quantity || 1);
        this.items.push({
          cart_key: `${prodId}_${Date.now()}_${Math.random().toString(36).substr(2, 4)}`,
          product_id: prodId,
          name: it.name || it.product_name || 'صنف',
          price: p,
          qty: q,
          barcode: it.barcode || '',
          local_code: it.local_code || '',
          unit_type: it.unit_type || (it.is_scale ? 'weight' : 'piece'),
          unit: it.unit || (it.is_scale ? 'كجم' : 'قطعة'),
          is_scale: it.is_scale || false,
          is_pack: it.is_pack || false,
          pack_multiplier: it.pack_multiplier || 1
        });
      });
      
      this.customerName = ord.customer_name || 'عميل نقدي';
      this.customerPhone = ord.customer_phone || '';
      this.customerAddress = ord.customer_address || '';
      this.deliveryPerson = ord.delivery_person || '';
      this.deliveryFee = parseFloat(ord.delivery_fee || 0);
      this.discountAmount = parseFloat(ord.discount || ord.discount_amount || 0);
      
      const isDelivery = ord.order_type === 'delivery' || this.deliveryFee > 0 || !!this.deliveryPerson;
      if (isDelivery) {
        window.app?.setOrderType('delivery');
      } else {
        window.app?.setOrderType('hall');
      }

      // Update input fields if they exist
      const nameInput = document.getElementById('checkout-delivery-customer-name');
      if (nameInput) nameInput.value = this.customerName;
      const phoneInput = document.getElementById('checkout-delivery-customer-phone');
      if (phoneInput) phoneInput.value = this.customerPhone;
      const addrInput = document.getElementById('checkout-delivery-customer-address');
      if (addrInput) addrInput.value = this.customerAddress;
      const feeInput = document.getElementById('checkout-delivery-fee');
      if (feeInput) feeInput.value = this.deliveryFee;
      
      this.saveToStorage();
      this.render();
      
      window.app?.switchView('pos');
      window.app?.showToast(`✏️ تم فتح الأوردر #${this.editingOrderId} للتعديل في السلة. أضف أو احذف الأصناف ثم اضغط حفظ التعديلات!`, 'info');
      
    } catch (err) {
      window.app?.showLoading(false);
      console.error('Error loading order for edit:', err);
      window.app?.showToast('خطأ أثناء تحميل الأوردر للتعديل', 'error');
    }
  }

  cancelOrderEditing(confirmBefore = true) {
    if (confirmBefore && !confirm('هل أنت متأكد من إلغاء وضع التعديل وتفريغ السلة؟')) {
      return;
    }
    const oldId = this.editingOrderId;
    this.editingOrderId = null;
    this.editingOrderData = null;
    this.clearCart();
    this.render();
    if (oldId) {
      window.app?.showToast(`تم إلغاء تعديل الأوردر #${oldId}`, 'info');
    }
  }

  async saveOrderEdits() {
    if (!this.editingOrderId) return;
    if (this.items.length === 0) {
      window.app?.showToast('لا يمكن حفظ الأوردر بدون أصناف!', 'warning');
      return;
    }
    
    window.app?.showLoading(true, `جاري حفظ تعديلات الأوردر #${this.editingOrderId}...`);
    try {
      const subtotal = this.getSubtotal();
      const total = this.getTotal();
      const orderType = window.app?.currentOrderType || (this.deliveryFee > 0 ? 'delivery' : 'hall');
      
      const payload = {
        order_id: this.editingOrderId,
        items: this.items,
        items_json: JSON.stringify(this.items),
        subtotal: subtotal,
        total_price: total,
        discount_amount: this.discountAmount || 0,
        delivery_fee: this.deliveryFee || 0,
        delivery_person: this.deliveryPerson || '',
        customer_name: this.customerName || 'عميل نقدي',
        customer_phone: this.customerPhone || '',
        customer_address: this.customerAddress || '',
        order_type: orderType
      };
      
      const res = await window.api.updateOrder(payload);
      window.app?.showLoading(false);
      
      if (res && res.success) {
        const savedId = this.editingOrderId;
        window.posScanner?.playSuccessBeep();
        window.app?.showToast(`✅ تم حفظ وتحديث الأوردر #${savedId} بنجاح!`, 'success');
        
        // Reset editing state
        this.editingOrderId = null;
        this.editingOrderData = null;
        this.clearCart();
        this.render();
        
        // Refresh orders and sales invoices
        window.ordersController?.loadSalesInvoices();
        window.ordersController?.loadOrders();
        window.deliverySettlementController?.loadDrivers();
        window.deliverySettlementController?.loadUnassignedOrders();
      } else {
        window.app?.showToast(res?.error || 'فشل حفظ التعديلات على السيرفر', 'error');
      }
    } catch (err) {
      window.app?.showLoading(false);
      console.error('Error saving order edits:', err);
      window.app?.showToast('خطأ أثناء حفظ التعديلات', 'error');
    }
  }


  // ==================== DREAMSOFT REPLICA ACTIONS ====================
  setDsOrderType(val) {
    this.orderType = (val === 'delivery') ? 'delivery' : 'hall';
    const statusText = document.getElementById('ds-status-indicator-text');
    if (statusText) {
      statusText.textContent = this.orderType === 'delivery' ? 'فاتورة مبيعات : دليفري' : 'فاتورة مبيعات : نقدي';
    }
    const delivFeeDisplay = document.getElementById('ds-delivery-fee-display');
    if (delivFeeDisplay) {
      delivFeeDisplay.value = this.orderType === 'delivery' ? parseFloat(this.deliveryFee || 0).toFixed(2) : '0.00';
    }
    this.render();
    if (this.orderType === 'delivery' && Array.isArray(this.items) && this.items.length > 0 && window.app?.openCheckoutModal) {
      window.app.openCheckoutModal();
    }
  }

  removeLastItem() {
    if (!this.items || this.items.length === 0) {
      window.app?.showToast('لا توجد أصناف لحذفها من الفاتورة', 'info');
      return;
    }
    const removed = this.items.pop();
    this.saveToStorage();
    this.render();
    window.app?.showToast(`تم حذف الصنف (${removed.name || ''}) من الفاتورة (Del)`, 'info');
  }

  async holdCart() {
    if (!this.items || this.items.length === 0) {
      window.app?.showToast('السلة فارغة، لا يوجد ما يتم حفظه مؤقتاً', 'warning');
      return;
    }

    const itemsCopy = JSON.parse(JSON.stringify(this.items));
    const custName = this.customerName || 'عميل نقدي';
    const custPhone = this.customerPhone || '';
    const ordType = this.orderType || 'hall';
    const delivFee = parseFloat(this.deliveryFee || 0);
    const subtotal = this.getSubtotal();
    const discount = this.discountAmount || 0;
    const total = this.getTotal();
    const notes = document.getElementById('ds-invoice-notes')?.value || '';

    window.app?.showLoading(true, 'جاري حفظ الفاتورة مؤقتاً ومزامنتها مع دريم سوفت...');

    try {
      let orderId = 'TEMP-' + Date.now();
      if (window.api && typeof window.api.pushSale === 'function') {
        const res = await window.api.pushSale({
          customer: custName,
          phone: custPhone,
          address: this.customerAddress || '',
          delivery_person: this.deliveryDriver || '',
          delivery_fee: ordType === 'delivery' ? delivFee : 0,
          order_type: ordType === 'delivery' ? 'delivery' : 'temp',
          is_temp: true,
          payment_method: 'معلق (مؤقت)',
          discount: discount,
          total: total,
          cashier_name: window.auth?.currentUser?.name || 'كاشير المحل',
          source: 'dreamsoft_pos',
          items: itemsCopy
        });
        if (res && res.success && (res.order_id || res.remote_id)) {
          orderId = res.order_id || res.remote_id;
        }
      }

      // Also keep local copy in heldCarts
      const heldCarts = JSON.parse(localStorage.getItem('pos_held_carts') || '[]');
      const nowLocalDt = window.getLocalISODateTime ? window.getLocalISODateTime() : new Date().toISOString();
      heldCarts.push({
        id: orderId,
        created_at: nowLocalDt,
        customer_name: custName,
        customer_phone: custPhone,
        order_type: ordType,
        delivery_fee: delivFee,
        notes: notes,
        items: itemsCopy
      });
      localStorage.setItem('pos_held_carts', JSON.stringify(heldCarts));

      window.app?.showLoading(false);
      window.posScanner?.playSuccessBeep();

      // Clear cart and start fresh new sale
      this.clearCart();
      const notesEl = document.getElementById('ds-invoice-notes');
      if (notesEl) notesEl.value = '';
      this.newSale();

      window.app?.showToast(`✅ تم حفظ الفاتورة مؤقتاً برقم #${orderId} وبدء فاتورة جديدة! (تتم المزامنة مع دريم سوفت F8)`, 'success');
      document.getElementById('ds-barcode-input')?.focus();

    } catch (e) {
      window.app?.showLoading(false);
      console.warn('Hold cart error:', e);
      const heldCarts = JSON.parse(localStorage.getItem('pos_held_carts') || '[]');
      const nowLocalDt = window.getLocalISODateTime ? window.getLocalISODateTime() : new Date().toISOString();
      heldCarts.push({
        id: 'held_' + Date.now(),
        created_at: nowLocalDt,
        customer_name: custName,
        customer_phone: custPhone,
        order_type: ordType,
        delivery_fee: delivFee,
        notes: notes,
        items: itemsCopy
      });
      localStorage.setItem('pos_held_carts', JSON.stringify(heldCarts));
      this.clearCart();
      this.newSale();
      window.app?.showToast('تم حفظ الفاتورة مؤقتاً محلياً وبدء فاتورة جديدة ✨', 'info');
      document.getElementById('ds-barcode-input')?.focus();
    }
  }

  restoreHeldCart(idxOrId) {
    let heldCarts = JSON.parse(localStorage.getItem('pos_held_carts') || '[]');
    let idx = -1;
    if (typeof idxOrId === 'number') {
      idx = idxOrId;
    } else {
      idx = heldCarts.findIndex(c => c.id === idxOrId);
    }
    if (idx === -1 || !heldCarts[idx]) return;
    if (this.items.length > 0 && !confirm('السلة الحالية بها أصناف، هل تريد استبدالها بأصناف الفاتورة المؤقتة؟')) {
      return;
    }
    const held = heldCarts.splice(idx, 1)[0];
    localStorage.setItem('pos_held_carts', JSON.stringify(heldCarts));
    this.items = held.items || [];
    this.customerName = held.customer_name || 'عميل نقدي';
    this.customerPhone = held.customer_phone || '';
    this.orderType = held.order_type || 'hall';
    this.deliveryFee = held.delivery_fee || 0;
    const notesEl = document.getElementById('ds-invoice-notes');
    if (notesEl && held.notes) notesEl.value = held.notes;
    this.saveToStorage();
    this.render();
    this.closeTempInvoicesModal();
    window.app?.showToast('تم استدعاء الفاتورة المؤقتة إلى السلة بنجاح 📋', 'success');
  }

  deleteHeldCart(idxOrId) {
    let heldCarts = JSON.parse(localStorage.getItem('pos_held_carts') || '[]');
    if (typeof idxOrId === 'number') {
      heldCarts.splice(idxOrId, 1);
    } else {
      heldCarts = heldCarts.filter(c => c.id !== idxOrId);
    }
    localStorage.setItem('pos_held_carts', JSON.stringify(heldCarts));
    this.loadTempInvoices();
    window.app?.showToast('تم حذف الفاتورة المؤقتة', 'info');
  }

}

window.cart = new POSCart();

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
      window.cart?.render();
    });
  } else {
    window.cart?.render();
  }
}
