<?php

return [
    'mail' => [
        'subject' => 'Tu código para entrar',
        'greeting' => 'Hola :name,',
        'intro' => 'Usa este código para entrar. Solo vale una vez:',
        'expires' => 'Caduca en :minutes minutos.',
        'ignore' => 'Si no lo pediste tú, ignora este mensaje: nadie puede entrar sin el código.',
        'salutation' => 'Saludos, :app',
    ],
    'secured' => [
        'subject' => 'Se aseguró tu cuenta',
        'greeting' => 'Hola :name,',
        'body' => 'Se aseguró tu cuenta al verificar tu correo: se cambió la contraseña y se cerraron las sesiones, claves de API y 2FA anteriores.',
        'ignore' => 'Si no fuiste tú, restablece tu contraseña y contacta con soporte.',
        'salutation' => 'Saludos, :app',
    ],
    'sms' => 'Tu código de acceso es :code. Caduca en :minutes minutos. No lo compartas.',
];
