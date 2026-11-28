# Changelog

## [1.3.0] - 2026-11-28

### Přidáno
- **Logo PayPal je součástí modulu** (`assets/paypal-logo.svg`) a v pokladně se zobrazí automaticky na každém webu, výchozí výška 35 px. Pole „Logo v pokladně“ slouží jen k přepsání (vlastní URL), `-` logo vypne.

## [1.2.0] - 2026-11-28

### Přidáno
- **Logo v pokladně**: URL loga (např. z knihovny médií) a jeho výška. Výchozí výška je 35 px jako u původní PayPal brány. Logo má pevnou výšku nezávisle na CSS šablony, přijímá se jen https.
- **Název na výpisu zákazníka** (`statement_descriptor`): PayPal zobrazí `PAYPAL*NÁZEV` (max. 22 znaků), např. `UITGEORGIE` nebo `ALLESGEORGISCHE`. Prázdné pole použije doménu e-shopu. Text se při uložení ověří podle pravidel Stripe.

## [1.1.0] - 2026-11-28

### Změněno
- **Modul funguje samostatně, bez pluginu WooCommerce Stripe Gateway.** Stačí API klíč Stripe (omezený klíč s 6 oprávněními). Na webu jen s PayPalem není potřeba plugin Stripe ani párování přes „Connect with Stripe“.
- Nové nastavení **Režim**: Automaticky (podle pluginu Stripe, bez něj live), Live, Test.
- Klíče z nastavení deaktivovaného pluginu Stripe se nepoužívají.
- Tabulka stavu ukazuje, odkud se berou režim a klíč. Plugin Stripe je označený jako nepovinný.
- Změna režimu automaticky vytvoří webhook pro nový režim.

## [1.0.1] - 2026-11-28

### Opraveno
- PayPal nešel spustit, když je plugin WooCommerce Stripe Gateway propojený přes **„Connect with Stripe“**. Klíč této aplikace jedná jako Connect platforma a Stripe pro ni PayPal odmítá („does not support Connect charges“).

### Přidáno
- Pole **Vlastní API klíč Stripe (live/test)** v nastavení modulu. Má přednost před klíčem pluginu Stripe. Uložený klíč se nikdy nevypisuje do stránky, ověřuje se jeho formát a režim. Po změně klíče se webhook automaticky vytvoří znovu.
- Automatická diagnóza: když Stripe odmítne PayPal pro Connect klíč, PayPal se v pokladně skryje a v nastavení i v administraci se zobrazí, co udělat.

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
