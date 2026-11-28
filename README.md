# Bombora PayPal via Stripe

PayPal jako platební metoda ve WooCommerce, kterou **zpracovává Stripe** (bez přímého napojení na PayPal). Je to modul **Bombora Manageru** (*Bombora → Moduly*) a zapíná se a vypíná jako ostatní moduly.

| | |
|---|---|
| Složka pluginu | `bombora-stripe-paypal` |
| Repozitář | `bombora-tech/stripe-paypal-support` |
| Asset releasu | `bombora-stripe-paypal.zip` + `.sha256` |
| Nastavení | *WooCommerce → Nastavení → Platby → PayPal (via Stripe)* |
| Požadavky | WooCommerce 8+, WooCommerce Stripe Gateway (propojený), PHP 8.0+, klasická pokladna (shortcode / Bricks) |

## Zprovoznění
1. Ve Stripe Dashboardu je zapnutý PayPal (*Settings → Payment methods*).
2. *Bombora → Moduly* → **Bombora PayPal via Stripe** → Instalovat → Aktivovat.
3. *WooCommerce → Platby → PayPal (via Stripe)* → **Zapnout** → Uložit.

**Pokud je plugin Stripe propojený přes „Connect with Stripe“** (OAuth aplikace WooCommerce), Stripe s jeho klíčem PayPal nepovolí. Pak do pole **Vlastní API klíč Stripe (live)** vložte klíč vlastního účtu: Stripe Dashboard → Developers → API keys → *Create restricted key* s oprávněními PaymentIntents Write, Refunds Write, Disputes Read a Webhook Endpoints Write. Případně použijte Secret key. Modul tento stav sám rozpozná a ukáže ho v tabulce stavu.

Jinak se klíče a režim (live/test) přebírají z pluginu WooCommerce Stripe Gateway. Webhook ve Stripe se **vytvoří automaticky** přes Stripe API a jeho tajný klíč se uloží. Ve Stripe se nic ručně nenastavuje.

## Jak to funguje
- Zákazník se v pokladně přesměruje na PayPal a zpět. Na pozadí vznikne Stripe PaymentIntent s `payment_method_types=paypal`.
- Stav objednávky se nastavuje třemi nezávislými cestami: při **návratu zákazníka**, **webhookem** a **kontrolou na pozadí** každých 15 minut. Platba se tak potvrdí i v případě, že webhook nefunguje.
- Než se objednávka označí jako zaplacená, ověří se částka a měna. Při nesouladu jde objednávka do stavu „Čeká na vyřízení“.
- **Refundace se dělají ve Stripe Dashboardu.** Do objednávky ve WooCommerce se automaticky zapíší jako refundace (částečné i plné, bez druhého pohybu peněz). Refundace, která ve Stripe později selže, se z WooCommerce zase odebere. Refundace spuštěná z WooCommerce funguje taky a nezapíše se dvakrát.
- **Spor (dispute)** přepne objednávku do stavu „Čeká na vyřízení“ a přidá poznámku. Uzavření sporu se zapíše jen jako poznámka, stav se automaticky nemění.
- Při opakovaném pokusu o platbu se předchozí nedokončený PaymentIntent zruší. Pokud mezitím prošel, nový se nevytvoří, takže stejnou objednávku nelze zaplatit dvakrát.
- Při **deaktivaci** modulu se webhook ve Stripe smaže. Při opětovné aktivaci a zapnutí brány se vytvoří znovu.

Platby karet a Klarny přes plugin Stripe Gateway modul ignoruje (pracuje jen se svými PaymentIntenty s vlastním podpisem v metadatech). Plugin Stripe Gateway naopak ignoruje tyto PayPal platby.

## Vydání nové verze
1. Zvýšit `Version:` v hlavičce a `BSPP_VERSION`.
2. Doplnit `CHANGELOG.md`.
3. Push do `main`. GitHub Action spustí testy a vytvoří Release `vX.Y.Z` se ZIPem a SHA-256. Bombora Manager si aktualizaci stáhne sám.

## Testy
```
php tests/run.php
```
Funkční a útočné scénáře proti falešnému Stripe API (bez sítě). Spouští se i v CI na PHP 8.0–8.3 a při `build.sh`.

Výsledky bezpečnostní kontroly: [SECURITY-REVIEW.md](SECURITY-REVIEW.md).
