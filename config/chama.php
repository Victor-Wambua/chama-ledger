<?php

declare(strict_types=1);

return [
    // One-click sign-in buttons for the synthetic demo chama. Never enable with real data.
    'demo_logins' => (bool) env('CHAMA_DEMO_LOGINS', false),

    // Which channels members are messaged on: mail (the log mailer by default), sms and whatsapp (both log STUBS).
    'channels' => array_filter(explode(',', (string) env('CHAMA_CHANNELS', 'mail,sms'))),

    // Send notifications (mail/SMS/WhatsApp channels). The demo seeder turns this off while it generates history.
    'notify' => true,
];
