# Changelog

## [1.0.0] - 2026-11-28

### Přidáno
- Platební brána **PayPal (via Stripe)** pro klasickou pokladnu (shortcode / Bricks), HPOS kompatibilní. Klíče a režim live/test se přebírají z pluginu WooCommerce Stripe Gateway.
- **Automatický webhook**: endpoint ve Stripe se vytvoří přes API, při každém uložení nastavení a denně se zkontroluje, při chybě opraví a při deaktivaci smaže. Endpointy pluginu Stripe Gateway zůstávají nedotčené.
- Potvrzení platby třemi cestami (návrat zákazníka, webhook, kontrola na pozadí každých 15 minut) a ověření částky a měny.
- **Refundace ze Stripe Dashboardu** se automaticky zapisují do objednávek ve WooCommerce (částečné i plné). Refundace, které ve Stripe selžou, se zase odeberou.
- **Spor** přepne objednávku do stavu „Čeká na vyřízení“.
- Ochrana proti dvojí platbě při opakovaném pokusu a upozornění na duplicitní nebo osiřelé platby.
- Kontrola, zda je PayPal ve Stripe účtu aktivní (jinak se metoda v pokladně skryje). Tabulka stavu v nastavení.
- Výchozí texty a hlášky pro zákazníky v DE, NL, CS, SK a FR. Administrace v češtině a němčině.
