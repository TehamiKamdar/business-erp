// [label, path, module, permission]
export const platformMenu = [
  { title: 'Platform', items: [['Dashboard', '/platform'], ['Companies', '/platform/companies']] },
]

const group = (title, module, rows) => ({
  title,
  items: rows.map(([label, path, permission, own]) => [label, path, own ?? module, permission]),
})

export const tenantMenu = [
  { title: 'Overview', items: [['Dashboard', '/']] },
  group('Inventory', 'inventory', [
    ['Products', '/products', 'products.view'],
    ['Warehouses', '/warehouses', 'warehouses.view'],
    ['Opening stock', '/opening-stock', 'opening_stocks.view'],
    ['Adjustments', '/adjustments', 'stock_adjustments.view'],
    ['Stock on hand', '/stock', 'reports.stock'],
  ]),
  group('Purchase', 'purchase', [
    ['Suppliers', '/suppliers', 'suppliers.view'],
    ['Purchase orders', '/purchase-orders', 'purchase_orders.view', 'purchase_orders'],
    ['Goods receipts', '/goods-receipts', 'goods_receipts.view'],
    ['Supplier invoices', '/supplier-invoices', 'supplier_invoices.view'],
    ['Supplier payments', '/supplier-payments', 'supplier_payments.view'],
  ]),
  group('Sales', 'sales', [
    ['Customers', '/customers', 'customers.view'],
    ['Sales orders', '/sales-orders', 'sales_orders.view'],
    ['Deliveries', '/deliveries', 'deliveries.view', 'delivery'],
    ['Sales invoices', '/sales-invoices', 'sales_invoices.view'],
    ['Receipts', '/receipts', 'customer_payments.view'],
  ]),
  group('Accounting', 'accounting', [
    ['Chart of accounts', '/accounts', 'chart_of_accounts.view'],
    ['Journal entries', '/journals', 'journal_entries.view'],
    ['General ledger', '/ledger', 'general_ledger.view'],
    ['Trial balance', '/trial-balance', 'trial_balance.view'],
  ]),
]

export function visibleMenu(me) {
  if (me.user.is_platform_admin) return platformMenu
  const perms = new Set(me.permissions.map((p) => p.slug))
  return tenantMenu
    .map((g) => ({ ...g, items: g.items.filter(([, , module, permission]) =>
      (!module || me.modules?.includes(module)) && (!permission || perms.has(permission))) }))
    .filter((g) => g.items.length)
}
