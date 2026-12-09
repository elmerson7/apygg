<?php

return [
    'mail' => [
        'subject' => 'Your sign-in code',
        'greeting' => 'Hello :name,',
        'intro' => 'Use this code to sign in. It can be used only once:',
        'expires' => 'It expires in :minutes minutes.',
        'ignore' => 'If you did not request it, ignore this message: nobody can sign in without the code.',
        'salutation' => 'Regards, :app',
    ],
    'secured' => [
        'subject' => 'Your account was secured',
        'greeting' => 'Hi :name,',
        'body' => 'Your account was secured when your email was verified: the password was changed and previous sessions, API keys and 2FA were closed.',
        'ignore' => 'If this was not you, reset your password and contact support.',
        'salutation' => 'Regards, :app',
    ],
    'sms' => 'Your sign-in code is :code. It expires in :minutes minutes. Do not share it.',
];
