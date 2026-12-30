/**
 * Syrian Home Supermarket - REST API Client Layer
 * Handles communication with https://syrianhouse.weptron.com/api_sync.php
 */

if (typeof window !== 'undefined') {
  window.getLocalISODate = function (d = new Date()) {
    const dt = d instanceof Date ? d : new Date(d);
    const pad = n => String(n).padStart(2, '0');
    return `${dt.getFullYear()}-${pad(dt.getMonth() + 1)}-${pad(dt.getDate())}`;
  };
  window.getLocalISODateTime = function (d = new Date()) {
    const dt = d instanceof Date ? d : new Date(d);
    const pad = n => String(n).padStart(2, '0');
    return `${dt.getFullYear()}-${pad(dt.getMonth() + 1)}-${pad(dt.getDate())} ${pad(dt.getHours())}:${pad(dt.getMinutes())}:${pad(dt.getSeconds())}`;
  };
}

class SyrianHomeAPI {
  constructor() {
    if (typeof window !== 'undefined' && window.location && window.location.origin) {
      if (window.location.origin.includes('weptron.com') || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1') {
        this.baseUrl = `${window.location.origin}/api_sync.php`;
      } else {
        this.baseUrl = 'https://syrianhouse.weptron.com/api_sync.php';
      }
    } else {
      this.baseUrl = 'https://syrianhouse.weptron.com/api_sync.php';
    }
    this.apiKey = 'syrian_home_pos_secret_token_2026';
    this.isOnline = true;
  }

  /**
   * Helper method for GET requests with API Key
   */
  async get(action, params = {}) {
    const url = new URL(this.baseUrl, typeof window !== 'undefined' && window.location ? window.location.href : 'https://syrianhouse.weptron.com');
    url.searchParams.set('action', action);
    url.searchParams.set('api_key', this.apiKey);

    for (const [key, value] of Object.entries(params)) {
      if (value !== undefined && value !== null) {
        url.searchParams.set(key, value);
      }
    }

    try {
      const response = await fetch(url.toString(), {
        method: 'GET',
        headers: {
          'Accept': 'application/json',
          'Authorization': `Bearer ${this.apiKey}`,
          'X-API-KEY': this.apiKey
        }
      });

      if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
      }

      const data = await response.json();
      this.isOnline = true;
      return data;
    } catch (error) {
      console.error(`API GET error on action [${action}]:`, error);
      this.isOnline = false;
      throw error;
    }
  }

  /**
   * Helper method for POST requests with API Key
   */
  async post(action, bodyData = {}) {
    const url = new URL(this.baseUrl, typeof window !== 'undefined' && window.location ? window.location.href : 'https://syrianhouse.weptron.com');
    url.searchParams.set('action', action);
    url.searchParams.set('api_key', this.apiKey);

    try {
      const response = await fetch(url.toString(), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'Authorization': `Bearer ${this.apiKey}`,
          'X-API-KEY': this.apiKey
        },
        body: JSON.stringify(bodyData)
      });

      if (!response.ok) {
        throw new Error(`HTTP error! status: ${response.status}`);
      }

      const data = await response.json();
      this.isOnline = true;
      return data;
    } catch (error) {
      console.error(`API POST error on action [${action}]:`, error);
      this.isOnline = false;
      throw error;
    }
  }

  /**
   * 0. Verify Admin Password for POS Login / Lock Screen
   */
  async verifyAdminPassword(password) {
    return await this.post('verify_admin_password', { password });
  }

  /**
   * 1. Health check & Server Status
   */
  async ping() {
    try {
      const url = `${this.baseUrl}?action=ping`;
      const response = await fetch(url);
      return await response.json();
    } catch (error) {
      return { success: false, status: 'offline', error: error.message };
    }
  }

  /**
   * 2. Fetch all products from store
   */
  async getProducts() {
    return await this.get('get_products');
  }

  /**
   * 3. Lookup a product directly by barcode
   */
  async lookupBarcode(barcode) {
    try {
      const code = String(barcode || '').trim();
      if (!code) return { success: false, error: 'Empty barcode' };
      return await this.get('lookup_barcode', { barcode: code });
    } catch (e) {
      console.warn('lookupBarcode API notice:', e.message);
      return { success: false, error: e.message };
    }
  }

  /**
   * 3.1 Lookup a product directly by exact database ID
   */
  async lookupProductById(productId) {
    try {
      const pid = parseInt(productId, 10);
      if (!pid || pid <= 0) return { success: false, error: 'Invalid product ID' };
      return await this.get('lookup_barcode', { id: pid });
    } catch (e) {
      console.warn('lookupProductById API notice:', e.message);
      return { success: false, error: e.message };
    }
  }

  /**
   * 4. Submit a new sales invoice & deduct stock
   */
  async pushSale(salePayload) {
    return await this.post('push_sale', salePayload);
  }

  /**
   * 4.5 Get completed POS orders from cloud for multi-device synchronization
   */
  async getCompletedOrders(limit = 100) {
    return await this.get('get_completed_orders', { limit: limit });
  }

  /**
   * 5. Get invoice details by order_id or barcode
   */
  async getOrderDetails(orderId) {
    return await this.get('get_order_details', { order_id: orderId, barcode: orderId, q: orderId });
  }

  /**
   * 6. Process product return and restore inventory
   */
  async processReturn(returnPayload) {
    return await this.post('process_return', returnPayload);
  }

  /**
   * 7. Get online web orders
   */
  async getWebOrders(status = 'pending', sourceFilter = 'storefront') {
    return await this.get('get_web_orders', { status: status, source_filter: sourceFilter });
  }

  /**
   * 8. Update online web order status
   */
  async updateOrderStatus(orderId, status) {
    return await this.post('update_order_status', { order_id: orderId, status: status });
  }

  /**
   * 8.5 Update an existing order (items, totals, customer, delivery)
   */
  async updateOrder(payload) {
    return await this.post('update_order', payload);
  }

  /**
   * 9. Get POS Shift / Financial Reports
   */
  async getPosReports(params = 'today') {
    if (typeof params === 'string') {
      return await this.get('get_pos_reports', { period: params });
    }
    return await this.get('get_pos_reports', params || { period: 'today' });
  }

  /**
   * 10. Sync / Update Product Price, Cost, Stock, and Barcode
   */
  async syncProduct(productPayload) {
    return await this.post('sync_product', productPayload);
  }

  /**
   * 10.1 Quick update product selling price (تعديل سعر البيع أثناء البيع)
   */
  async updateProductPrice(productId, newPrice, localCode = '') {
    return await this.post('update_product_price', {
      product_id: productId,
      price: newPrice,
      local_code: localCode
    });
  }

  /**
   * 10.2 Quick update product unit type (تحويل سريع بين ميزان وقطعة)
   */
  async updateProductUnit(productId, isWeight) {
    return await this.post('update_product_unit', {
      product_id: productId,
      is_weight_based: isWeight ? 1 : 0,
      unit_type: isWeight ? 'weight' : 'piece'
    });
  }

  /**
   * 10.3 Real Background Web Push (VAPID)
   */
  async getVapidPublicKey() {
    return await this.get('get_vapid_public_key');
  }

  async savePushSubscription(subscriptionJson) {
    return await this.post('save_push_subscription', subscriptionJson);
  }

  async removePushSubscription(endpoint) {
    return await this.post('remove_push_subscription', { endpoint });
  }

  async sendTestPush() {
    return await this.post('send_test_push', {});
  }

  /**
   * 11. Record General Operating Expense
   */
  async recordExpense(expensePayload) {
    return await this.post('record_expense', expensePayload);
  }

  /**
   * 12. Pay Supplier & Deduct Balance
   */
  async paySupplier(supplierPayload) {
    return await this.post('pay_supplier', supplierPayload);
  }

  /**
   * 12.1 Receive From Supplier (مقبوض من مورد)
   */
  async receiveFromSupplier(supplierPayload) {
    return await this.post('receive_from_supplier', supplierPayload);
  }

  /**
   * 12.2 Get Supplier Receipts History
   */
  async getSupplierReceipts(supplierId = 0, limit = 50) {
    return await this.get('get_supplier_receipts', { supplier_id: supplierId, limit });
  }

  /**
   * 13. Get Suppliers, Expense Categories, and Partners List
   */
  async getPosMeta() {
    return await this.get('get_pos_meta');
  }

  /**
   * 14. Delete Product from Server Database
   */
  async deleteProduct(productId, barcode = '') {
    return await this.post('delete_product', { product_id: productId, barcode: barcode });
  }

  /**
   * 14.1 Push Print Job to Cashier Thermal Printer (الطباعة السحابية لطابعة الكاشير)
   */
  async pushPrintJob(jobPayload) {
    return await this.post('push_print_job', jobPayload);
  }

  /**
   * 15. Submit Purchase Invoice (تسجيل فاتورة مشتريات / توريد وزيادة المخزون)
   */
  async pushPurchase(purchasePayload) {
    return await this.post('push_purchase', purchasePayload);
  }

  /**
   * 16. Get Past Purchase Invoices
   */
  async getPurchases(limit = 50) {
    return await this.get('get_purchases', { limit: limit });
  }

  /**
   * 16.1 Get Purchase Invoice Details with Items
   */
  async getPurchaseDetails(purchaseId) {
    return await this.get('get_purchase_details', { purchase_id: purchaseId });
  }

  /**
   * 16.2 Edit Purchase Invoice
   */
  async editPurchase(payload) {
    return await this.post('edit_purchase', payload);
  }

  /**
   * 16.3 Delete Purchase Invoice
   */
  async deletePurchase(purchaseId) {
    return await this.post('delete_purchase', { purchase_id: purchaseId });
  }

  /**
   * 16.4 Edit Supplier Payment
   */
    /**
   * 16.35 Get Expense / Supplier Payment Details
   */
  async getExpenseDetails(expenseId) {
    return await this.get(`get_expense_details&expense_id=${expenseId}`);
  }

  /**
   * 16.36 Get Supplier Receipt Details
   */
  async getSupplierReceiptDetails(receiptId) {
    return await this.get(`get_supplier_receipt_details&receipt_id=${receiptId}`);
  }

  async editSupplierPayment(payload) {
    return await this.post('edit_supplier_payment', payload);
  }

  /**
   * 16.5 Delete Supplier Payment
   */
  async deleteSupplierPayment(expenseId) {
    return await this.post('delete_supplier_payment', { expense_id: expenseId });
  }

  /**
   * 16.6 Edit Supplier Receipt
   */
  async editSupplierReceipt(payload) {
    return await this.post('edit_supplier_receipt', payload);
  }

  /**
   * 16.7 Delete Supplier Receipt
   */
  async deleteSupplierReceipt(receiptId) {
    return await this.post('delete_supplier_receipt', { receipt_id: receiptId });
  }

  /**
   * 17. Get Suppliers List
   */
  async getSuppliers() {
    return await this.get('get_suppliers');
  }

  /**
   * 17.1 Sync / Add / Update Supplier (إضافة أو تعديل مورد سحابياً)
   */
  async syncSupplier(supplierPayload) {
    return await this.post('sync_supplier', supplierPayload);
  }

  /**
   * 17.2 Get Supplier Ledger / Statement (كشف حساب مالي تفصيلي للمورد مع فلترة التاريخ)
   */
  async getSupplierLedger(supplierId, supplierName = '', fromDate = '', toDate = '') {
    const params = { supplier_id: supplierId };
    if (supplierName) params.supplier_name = supplierName;
    if (fromDate) params.from_date = fromDate;
    if (toDate) params.to_date = toDate;
    return await this.get('get_supplier_ledger', params);
  }

  /**
   * 17.3 Get Suppliers Comprehensive Report (تقرير إجمالي الموردين والمديونيات)
   */
  async getSuppliersReport() {
    return await this.get('get_suppliers_report');
  }

  /**
   * 18. Get Delivery Drivers List (جلب قائمة طياري الدليفري)
   */
  async getDeliveryDrivers() {
    return await this.get('get_delivery_drivers');
  }

  /**
   * 19. Sync / Add Delivery Driver (إضافة أو تعديل طيار دليفري)
   */
  async syncDeliveryDriver(driverPayload) {
    return await this.post('sync_delivery_driver', driverPayload);
  }


  /**
   * 19.1 Delete / Deactivate Delivery Driver (حذف أو تعطيل طيار دليفري)
   */
  async deleteDeliveryDriver(driverId, name = '', force = true) {
    return await this.post('delete_delivery_driver', {
      driver_id: driverId,
      name: name,
      force: force ? 1 : 0
    });
  }

  /**
   * 20. Assign Order to Driver (إسناد طلب لطيار بالاسم)
   */
  async assignDeliveryDriver(assignPayload) {
    return await this.post('assign_delivery_driver', assignPayload);
  }

  /**
   * 21. Settle Delivery Account (تصفية عهدة طيار دليفري)
   */
  async settleDeliveryAccount(settlePayload) {
    return await this.post('settle_delivery_account', settlePayload);
  }

  /**
   * 22. Get Driver Orders & Stats (جلب أوردرات وإحصائيات طيار دليفري محدد)
   */
  async getDriverOrders(driverName, driverId = null) {
    return await this.get('get_driver_orders', { driver_name: driverName, driver_id: driverId });
  }

  /**
   * 22.1 Get Unassigned Delivery Orders (جلب طلبات التوصيل المعلقة وبدون طيار)
   */
  async getUnassignedDeliveryOrders() {
    return await this.get('get_unassigned_delivery_orders');
  }

  /**
   * 22.1.1 Get Temporary & Active Invoices (جلب الفواتير المؤقتة والمعلقة)
   */
  async getTempInvoices() {
    return await this.get('get_temp_invoices');
  }

  /**
   * 22.2 Settle Ad-hoc / Temporary Delivery (تقفيل أوردر دليفري مؤقت بملاحظة وتوريد النقدية)
   */
  async settleAdhocDelivery(settlePayload) {
    return await this.post('settle_adhoc_delivery', settlePayload);
  }

  /**
   * 22.2.1 Settle Delivery Order & Transfer to Main Cashier
   * محاسبة أوردر الدليفري وترحيله نقداً للكاشير الأساسي بدون رسوم التوصيل
   */
  async settleDeliveryOrder(orderId, cashier = '', note = '') {
    return await this.post('settle_delivery_order', {
      order_id: orderId,
      cashier: cashier || (window.cart?.cashierNotes || 'كاشير المحل'),
      note: note
    });
  }

  /**
   * 22.3 Get Customer Info by Phone (جلب بيانات العميل المسجل بالهاتف تلقائياً)
   */
  async getCustomerByPhone(phone) {
    return await this.get('get_customer_by_phone', { phone: phone });
  }

  async lookupCustomer(phone) {
    return await this.get('lookup_customer', { phone: phone });
  }

  /**
   * 22.4 Search Customers (البحث في قاعدة بيانات العملاء بالاسم أو الهاتف أو العنوان)
   */
  async searchCustomers(query = '', page = 1, limit = 50) {
    return await this.get('search_customers', { q: query, page: page, limit: limit });
  }

  /**
   * 22.5 Sync All Customers from Web Orders (استخراج وتجميع بيانات العملاء من كافة الطلبات السابقة)
   */
  async syncAllWebCustomers() {
    return await this.post('sync_all_web_customers');
  }

  /**
   * 22.6 Save / Update Customer Data (حفظ أو تعديل بيانات عميل)
   */
  async saveCustomer(customerData) {
    return await this.post('save_customer', customerData);
  }

  /**
   * 22.7 Delete Customer (حذف عميل)
   */
  async deleteCustomer(customerId) {
    return await this.post('delete_customer', { id: customerId });
  }

  /**
   * 23. Get Employees List (جلب قائمة العمال والموظفين مع ملخص الرواتب والسلف)
   */
  async getEmployees(activeOnly = false) {
    return await this.get('get_employees', { active_only: activeOnly ? 1 : 0 });
  }

  /**
   * 24. Sync / Add / Update Employee (إضافة أو تعديل بيانات عامل)
   */
  async syncEmployee(employeePayload) {
    return await this.post('sync_employee', employeePayload);
  }

  /**
   * 25. Delete / Deactivate Employee (حذف نهائي أو إيقاف عامل)
   */
  async deleteEmployee(employeeId, name = '', force = true) {
    return await this.post('delete_employee', {
      employee_id: employeeId,
      name: name,
      force: force ? 1 : 0
    });
  }

  /**
   * 25b. Toggle Employee Active Status (إيقاف مؤقت أو إعادة تنشيط عامل)
   */
  async toggleEmployeeStatus(employeeId, isActive) {
    return await this.post('delete_employee', {
      employee_id: employeeId,
      force: 0,
      status: isActive ? 1 : 0
    });
  }

  /**
   * 26. Record Salary Payout / Advance (تسجيل صرف سلفة، راتب، مكافأة، خصم، يومية)
   */
  async recordSalaryPayout(payoutPayload) {
    return await this.post('record_salary_payout', payoutPayload);
  }

  /**
   * 27. Get Employee Financial Ledger (كشف حساب مالي تفصيلي لعامل)
   */
  async getEmployeeLedger(employeeId, monthYear = '') {
    const params = { employee_id: employeeId };
    if (monthYear) params.month_year = monthYear;
    return await this.get('get_employee_ledger', params);
  }

  /**
   * 28. Get General Salary Payouts Log (سجل مدفوعات الرواتب والسلف العامة)
   */
  async getSalaryPayouts(monthYear = '', limit = 50) {
    const params = { limit: limit };
    if (monthYear) params.month_year = monthYear;
    return await this.get('get_salary_payouts', params);
  }

  /**
   * 29. Categories & Subcategories API (جلب ومزامنة وحذف التصنيفات الرئيسية والفرعية)
   */
  async getCategories() {
    return await this.get('get_categories');
  }

  async syncCategory(categoryPayload) {
    return await this.post('sync_category', categoryPayload);
  }

  async deleteCategory(categoryPayload) {
    return await this.post('delete_category', categoryPayload);
  }

  async renameCategory(categoryPayload) {
    return await this.post('rename_category', categoryPayload);
  }

  /**
   * 30. System Reset & Data Wipe (إعادة ضبط وتصفير النظام من الإعدادات)
   * Modes:
   *  - zero_quantities_and_balances
   *  - wipe_sales_and_operations
   *  - factory_reset_all
   */
  async searchProducts(query, limit = 30, filter = 'all') {
    return this.get('search_products', { q: query, limit, filter });
  }

  async uploadProductImage(payload) {
    return this.post('upload_product_image', payload);
  }

  async deleteProductImage(productId, imageId = 0) {
    return this.post('delete_product_image', { product_id: productId, image_id: imageId });
  }

  async updateInventoryStock(payload) {
    return this.post('update_inventory_stock', payload);
  }

  async getInventoryAdjustments(limit = 30) {
    return this.get('get_inventory_adjustments', { limit });
  }

  async systemReset(mode, wipeProducts = 0) {
    const payload = {
      action: 'system_reset',
      mode: mode,
      confirm_token: 'CONFIRM_RESET_SYRIA_2026'
    };
    if (mode === 'factory_reset_all') {
      payload.wipe_products = wipeProducts ? 1 : 0;
    }
    return await this.post('system_reset', payload);
  }
}

window.api = new SyrianHomeAPI();

