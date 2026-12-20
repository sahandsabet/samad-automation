<?php
return [
    'db_host'  => 'localhost',
    'db_name'  => '',
    'db_user'  => '',
    'db_pass'  => '',

    'enc_key'  => '',
    
    'admin_password_hash' => '',
    
    'sub_days'           => 30,   // Subscription time
    'trial_offset_days'  => 23,   // 30 - Free trial
    'payment_mode'       => 'samad_credit',
    'price_rial'         => 490000,  // 50'000 Tomans
    'credit_transfer_to' => '404243022', // Admin Samad account
    'active_days'        => 5, // Active days in a week
    
    'timezone'           => 'Asia/Tehran',
    'debug_mode'         => true, // For cron heartbeat
];
