# Bombora PayPal via Stripe

PayPal jako platební metoda ve WooCommerce, kterou **zpracovává Stripe** (bez přímého napojení na PayPal). Je to modul **Bombora Manageru** (*Bombora → Moduly*) a zapíná se a vypíná jako ostatní moduly.

| | |
|---|---|
| Složka pluginu | `bombora-stripe-paypal` |
| Repozitář | `bombora-tech/stripe-paypal-support` |
| Asset releasu | `bombora-stripe-paypal.zip` + `.sha256` |
| Nastavení | *WooCommerce → Nastavení → Platby → PayPal (via Stripe)* |
| Požadavky | WooCommerce 8+, PHP 8.0+, klasická pokladna (shortcode / Bricks), API klíč Stripe. Plugin WooCommerce Stripe Gateway **není nutný**. |

## Zprovoznění
1. Ve Stripe Dashboardu zapnout PayPal (*Settings → Payment methods*). Jednou pro každý Stripe účet.
2. Vytvořit API klíč: *Developers → API keys → Create secret key → Building your own integration → Custom permissions*. Oprávnění: Payment Intents **Write**, Payment Methods **Write**, Charges and Refunds **Write**, Payment Disputes **Read**, Webhook Endpoints **Write**, Accounts **Read**. Klíč (`rk_live_…`) se zobrazí jen jednou.
3. *Bombora → Moduly* → **Bombora PayPal via Stripe** → Instalovat → Aktivovat.
4. *WooCommerce → Platby → PayPal (via Stripe)*: vložit klíč, zvolit režim, Zapnout, Uložit.

Webhook se ve Stripe vytvoří automaticky. Párování přes „Connect with Stripe“ ani plugin WooCommerce Stripe Gateway nejsou potřeba. Když je plugin Stripe na webu nainstalovaný (karty, Klarna), oba fungují vedle sebe a nijak se neovlivňují. Klíč pluginu Stripe slouží jen jako záloha, a to pouze tehdy, když nejde o Connect klíč, pro který Stripe PayPal odmítá.

## Vzhled
- **Logo v pokladně**: logo PayPal je přibalené v modulu a zobrazí se automaticky (35 px). Vlastní URL ho přepíše, `-` ho vypne.
- **Název na výpisu**: zákazník v PayPalu a na výpisu vidí `PAYPAL*NÁZEV`. Výchozí je doména e-shopu, lze přepsat (5–22 znaků).
- Název a logo na samotné přihlašovací stránce PayPalu se per platba nastavit nedají. Bere je PayPal z profilu Stripe účtu (*Settings → Public details / Branding*).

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
