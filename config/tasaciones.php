<?php

return [
    // Carpeta física donde se guardan las fotos de tasaciones precargadas (UNC, contenedor 156).
    // Estructura: {ruta}\tasacion_{id}\{archivo}
    'fotos_ruta_fisica' => env('TASACIONES_FOTOS_RUTA', '\\\\10.10.10.156\\compartida\\TASACIONES'),

    // Prefijo de la URL pública (alias de Apache que apunta a la carpeta anterior).
    'fotos_url_base' => env('TASACIONES_FOTOS_URL_BASE', '/tasaciones'),
];
