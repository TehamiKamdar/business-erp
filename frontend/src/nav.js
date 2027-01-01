// [label, path, module, permission]
export const platformNav = [
  ['Platform', [['Dashboard', '/platform'], ['Companies', '/platform/companies']]],
]

export const companyNav = [
  ['Overview', [['Dashboard', '/app']]],
  ['Catalog', [
    ['Products', '/app/products', 'inventory', 'products.view'],
    ['Warehouses', '/app/warehouses', 'inventory', 'warehouses.view'],
    ['Opening stock', '/app/opening-stock', 'inventory', 'opening_stocks.view'],
    ['Stock on hand', '/app/stock', 'inventory', 'reports.stock'],
  ]],
  ['Purchasing', [
    ['Suppliers', '/app/suppliers', 'purchase', 'suppliers.view'],
    ['Purchase orders', '/app/purchase-orders', 'purchase_orders', 'purchase_orders.view'],
    ['Goods receipts', '/app/goods-receipts', 'purchase', 'goods_receipts.view'],
    ['Supplier invoices', '/app/supplier-invoices', 'purchase', 'supplier_invoices.view'],
    ['Supplier payments', '/app/supplier-payments', 'purchase', 'supplier_payments.view'],
  ]],
  ['Sales', [
    ['Customers', '/app/customers', 'sales', 'customers.view'],
    ['Sales orders', '/app/sales-orders', 'sales', 'sales_orders.view'],
    ['Deliveries', '/app/deliveries', 'delivery', 'deliveries.view'],
    ['Sales invoices', '/app/sales-invoices', 'sales', 'sales_invoices.view'],
    ['Receipts', '/app/receipts', 'sales', 'customer_payments.view'],
  ]],
  ['Accounting', [
    ['Chart of accounts', '/app/accounts', 'accounting', 'chart_of_accounts.view'],
    ['General ledger', '/app/ledger', 'accounting', 'general_ledger.view'],
    ['Trial balance', '/app/trial-balance', 'accounting', 'trial_balance.view'],
  ]],
]
