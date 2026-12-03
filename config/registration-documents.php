<?php

return [
    // Development uses private local storage. This disk can later use a mounted QNAP share.
    'disk' => env('REGISTRATION_DOCUMENTS_DISK', 'registration_documents'),

    // Scanned OR/CR text is processed locally; no document is sent to an OCR service.
    'ocr' => [
        'enabled' => env('REGISTRATION_OCR_ENABLED', true),
        'tesseract' => env('REGISTRATION_OCR_TESSERACT', ''),
        'pdftoppm' => env('REGISTRATION_OCR_PDFTOPPM', ''),
        'tessdata' => env('REGISTRATION_OCR_TESSDATA', ''),
        'languages' => env('REGISTRATION_OCR_LANGUAGES', 'eng+spa'),
        'max_pages' => (int) env('REGISTRATION_OCR_MAX_PAGES', 3),
        'timeout' => (int) env('REGISTRATION_OCR_TIMEOUT', 45),
    ],

    // Registration Processing Channels
    'processing_channels' => [
        'Gateway Liason' => 'Gateway Liason',
        'Rehistro PH' => 'Rehistro PH',
    ],

    // Gateway Liason Officers
    'gateway_liaisons' => [
        'AUGUSTO CEACAR CRUZ',
        'AUGUSTO CEASAR CRUZ',
        'YSMAEL GUERRERO',
        'RICHARD AYSON',
        'IVY GRACE BALERITE',
        'EDMUND JABINIGAY',
        'ROLANDO MAUR',
        'NOEL SADAGNOT',
        'BRIAN REMONDE',
        'JUN RAMOS',
        'MARIA ANGELA LUZ',
        'Others',
    ],

    // Document Branding & Logos
    'header_wordmark' => 'images/no-bg-gateway-logo-black.png',
    'logo' => 'images/gateway-logo.png',
    'watermark' => 'images/no-bg-gateway-logo-black.png',
    'footer_notice' => 'This document has been electronically generated and verified through the Gateway New Vehicle Registration System.',
];
