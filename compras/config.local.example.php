<?php
return [
    'host' => 'localhost',
    'port' => 3306,
    'dbname' => 'compras',
    'user' => 'root',
    'pass' => '',
    'mail' => [
        'smtp_host'       => 'smtp.gmail.com',
        'smtp_port'       => 587,
        'smtp_encryption' => 'tls', // 'tls' (STARTTLS 587) o 'ssl' (SMTPS 465)
        'smtp_user'       => '',    // Tu correo de Gmail (ej. usuario@gmail.com)
        'smtp_pass'       => '',    // Contraseña de aplicación de Google (16 caracteres)
        'from_email'      => '',    // Correo remitente (normalmente el mismo Gmail)
        'from_name'       => 'Sistema de Gestión de Compras',
        'app_url'         => 'http://localhost:8000',
    ],
];
