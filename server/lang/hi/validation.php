<?php

/*
 * Hindi validation messages (ADR 0019): the rules this application uses.
 * Any rule missing here falls back to English (fallback_locale).
 */

return [
    'confirmed' => ':attribute की पुष्टि मेल नहीं खाती।',
    'current_password' => 'पासवर्ड गलत है।',
    'email' => ':attribute एक मान्य ईमेल पता होना चाहिए।',
    'in' => 'चुना गया :attribute अमान्य है।',
    'integer' => ':attribute एक पूर्ण संख्या होनी चाहिए।',
    'lowercase' => ':attribute छोटे अक्षरों में होना चाहिए।',
    'max' => [
        'array' => ':attribute में :max से अधिक आइटम नहीं होने चाहिए।',
        'numeric' => ':attribute :max से अधिक नहीं होना चाहिए।',
        'string' => ':attribute :max अक्षरों से अधिक नहीं होना चाहिए।',
    ],
    'min' => [
        'array' => ':attribute में कम से कम :min आइटम होने चाहिए।',
        'numeric' => ':attribute कम से कम :min होना चाहिए।',
        'string' => ':attribute कम से कम :min अक्षरों का होना चाहिए।',
    ],
    'password' => [
        'letters' => ':attribute में कम से कम एक अक्षर होना चाहिए।',
        'mixed' => ':attribute में कम से कम एक बड़ा और एक छोटा अक्षर होना चाहिए।',
        'numbers' => ':attribute में कम से कम एक अंक होना चाहिए।',
        'symbols' => ':attribute में कम से कम एक चिह्न होना चाहिए।',
        'uncompromised' => 'यह :attribute किसी डेटा लीक में सामने आ चुका है। कृपया कोई दूसरा :attribute चुनें।',
    ],
    'required' => ':attribute आवश्यक है।',
    'string' => ':attribute टेक्स्ट होना चाहिए।',
    'unique' => 'यह :attribute पहले से उपयोग में है।',
    'uuid' => ':attribute एक मान्य UUID होना चाहिए।',

    'attributes' => [
        'name' => 'नाम',
        'email' => 'ईमेल',
        'password' => 'पासवर्ड',
        'password_confirmation' => 'पासवर्ड की पुष्टि',
        'current_password' => 'मौजूदा पासवर्ड',
        'code' => 'कोड',
        'recovery_code' => 'रिकवरी कोड',
        'locale' => 'भाषा',
    ],
];
