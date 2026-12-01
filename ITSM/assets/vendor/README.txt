============================================================================
 VENDOR - mga library na naka-host sa server (hindi CDN)
============================================================================
 ANO ITO : Lokal na kopya para walang "pangit muna bago ang design" kapag
           bagong reload ang page (mabagal o walang internet sa CDN).

 LAMAN   : bootstrap/        Bootstrap v5.3.2  (css/bootstrap.min.css,
                                                js/bootstrap.bundle.min.js)
           bootstrap-icons/  Bootstrap Icons v1.13.1 (bootstrap-icons.min.css
                                                + fonts/)
           jquery/           jQuery v3.7.0
           datatables/       DataTables v1.13.6 (+ Bootstrap 5 style)
           fontawesome/      Font Awesome Free v6.4.0 (css/all.min.css + webfonts/)

 GAMIT   : Page na dumadaan sa admin/index.php o user/index.php:
             ../assets/vendor/bootstrap/css/bootstrap.min.css
           Page sa ugat (forgot_password.php):  assets/vendor/...
           Page sa assets/print/:               ../vendor/...

 PAG-UPDATE : palitan ang files mula sa
           https://cdn.jsdelivr.net/npm/bootstrap@<ver>/dist/
           https://cdn.jsdelivr.net/npm/bootstrap-icons@<ver>/font/
           https://code.jquery.com/jquery-<ver>.min.js
           https://cdn.datatables.net/<ver>/
           https://cdnjs.cloudflare.com/ajax/libs/font-awesome/<ver>/

           hanken-grotesk (font ng login): npm @fontsource-variable/hanken-grotesk (OFL)

 KAUGNAY : assets/css/page_boot.css + assets/js/page_boot.js -> nakatago
           ang laman hanggang handa (walang "pangit muna" pagka-reload).
============================================================================
