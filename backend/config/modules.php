<?php

// dependency wala module hamesha upar rahe
return [
    'inventory'         => ['name' => 'Inventory',         'depends_on' => null],
    'purchase'          => ['name' => 'Purchase',          'depends_on' => 'inventory'],
    'purchase_orders'   => ['name' => 'Purchase Orders',   'depends_on' => 'purchase'],
    'purchase_requests' => ['name' => 'Purchase Requests', 'depends_on' => 'purchase_orders'],
    'sales'             => ['name' => 'Sales',             'depends_on' => 'inventory'],
    'delivery'          => ['name' => 'Delivery',          'depends_on' => 'sales'],
    'accounting'        => ['name' => 'Accounting',        'depends_on' => null],
    'employees'         => ['name' => 'Employees',         'depends_on' => null],
    'attendance'        => ['name' => 'Attendance',        'depends_on' => 'employees'],
];