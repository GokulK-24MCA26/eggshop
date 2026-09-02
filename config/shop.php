<?php

return [
    // FIX 10: Centralize tray deposit price (was 20 vs 10 inconsistent)
    'tray_deposit' => env('TRAY_DEPOSIT', 20),
    'tray_purchase_deposit' => env('TRAY_PURCHASE_DEPOSIT', 10),
    'upi_id' => env('UPI_ID', ''),
];
