<?php

/*
|--------------------------------------------------------------------------
| Per-video look presets
|--------------------------------------------------------------------------
|
| The L3 dashboard lets the operator pin a creative family and a colour
| code on a job. The keys below are stored in the job meta and resolved
| by RenderPageController; the scene (public/assets/render.js) only ever
| receives concrete colours, never a command or a free-form string.
|
*/

return [
    'themes' => [
        'cinematic_luxury' => 'Cinéma luxe',
        'premium_product' => 'Produit premium',
        'futuristic_technology' => 'Tech futuriste',
        'editorial' => 'Éditorial',
        'corporate' => 'Corporate',
        'dynamic_commercial' => 'Pub dynamique',
        'industrial' => 'Industriel',
        'architectural_minimal' => 'Architectural minimal',
        'financial_motion' => 'Finance motion',
        'fashion_beauty' => 'Mode & beauté',
    ],

    'palettes' => [
        'or' => ['label' => 'Or champagne', 'primary' => '#E6C271', 'accent' => '#F5E6C8', 'bg1' => '#0A0C12', 'bg2' => '#161C28'],
        'cuivre' => ['label' => 'Rouge cuivre', 'primary' => '#D94841', 'accent' => '#F2A65A', 'bg1' => '#0E0A0C', 'bg2' => '#241318'],
        'bleu' => ['label' => 'Bleu électrique', 'primary' => '#3A86FF', 'accent' => '#8ECAE6', 'bg1' => '#070C16', 'bg2' => '#122238'],
        'vert' => ['label' => 'Vert émeraude', 'primary' => '#2FBF71', 'accent' => '#B7E4C7', 'bg1' => '#06110D', 'bg2' => '#0F2A20'],
        'platine' => ['label' => 'Blanc platine', 'primary' => '#CFD8E3', 'accent' => '#F2F6FA', 'bg1' => '#0B0D11', 'bg2' => '#1A2029'],
        'violet' => ['label' => 'Violet néon', 'primary' => '#9B5DE5', 'accent' => '#F15BB5', 'bg1' => '#0B0814', 'bg2' => '#221436'],
        'cyan' => ['label' => 'Cyan glacial', 'primary' => '#00E5FF', 'accent' => '#7CF9FF', 'bg1' => '#04090F', 'bg2' => '#08222B'],
        'ambre' => ['label' => 'Ambre chaud', 'primary' => '#FF9F1C', 'accent' => '#FFD166', 'bg1' => '#0D0803', 'bg2' => '#2A1A05'],
        'magenta' => ['label' => 'Magenta', 'primary' => '#F72585', 'accent' => '#FF8EC5', 'bg1' => '#0B040C', 'bg2' => '#2A0E1F'],
        'lime' => ['label' => 'Lime acide', 'primary' => '#7BFF6A', 'accent' => '#D2FF8F', 'bg1' => '#050B05', 'bg2' => '#12260F'],
    ],
];
