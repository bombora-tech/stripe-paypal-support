# Bezpečnostní hodnocení – Bombora PayPal via Stripe 1.3.0

Datum: 2026-11-28 · Rozsah: celý kód pluginu · Metoda: revize kódu z pohledu útočníka, statická analýza, funkční a útočné testy proti falešnému Stripe API.

## Automatické kontroly
| Kontrola | Výsledek |
|---|---|
| `php -l` (všechny soubory) | bez chyb |
| PHPStan **level 8** + WordPress a WooCommerce stubs | 0 skutečných chyb (3 hlášky jsou artefakty stubů, viz níže) |
| PHPCS `WordPress-Extra` | 0 chyb, 1 falešné varování (interval cronu 900 s sniff nerozpozná) |
| PHPCS sniffy `WordPress.Security.*`, `DB.*`, `DevelopmentFunctions`, `AlternativeFunctions` | **čisté** |
| `tests/run.php` | **196 asercí, 39 scénářů, vše prošlo** |
| Mutační kontrola (vypnutí ověření tokenu / časového okna podpisu) | testy selžou, takže tyto ochrany skutečně hlídají |

Hlášky PHPStanu, které nejsou chybou: `require_once` cesty (konstanta `BSPP_DIR` je ve stubu prázdná), `isset(WC()->cart)` (v reálném běhu může být `null`, stub tvrdí opak), `method_exists` na `WC_Stripe_API` (defenzivní kontrola kvůli budoucím verzím Stripe pluginu).

## Útočné scénáře (testováno)
| # | Útok | Ochrana | Stav |
|---|---|---|---|
| 1 | Podvržený webhook „platba proběhla“ | HMAC-SHA256 podpis (`hash_equals`), tajný klíč podle režimu události, časové okno 5 min | ✅ odmítnuto (400) |
| 2 | Replay starého webhooku | časové razítko mimo okno → 400; zpracování je navíc idempotentní | ✅ |
| 3 | Platný podpis, ale lživý obsah (stav, částka) | obsah události se **nepoužívá**, PaymentIntent se vždy znovu načte ze Stripe API | ✅ |
| 4 | Testovací událost / PaymentIntent pro live objednávku | samostatné tajné klíče, kontrola `livemode` proti režimu objednávky | ✅ |
| 5 | Návratová URL bez klíče objednávky nebo s cizím klíčem | `hash_equals` klíče objednávky, jinak přesměrování do košíku bez jakéhokoli API volání | ✅ |
| 6 | Vlastní zaplacený PaymentIntent (1 €) podstrčený k cizí objednávce (500 €) | metadata musí nést HMAC token objednávky (`wp_salt('auth')`), který zná jen web | ✅ |
| 7 | Zaplacení nižší částky nebo v jiné měně | porovnání `amount_received` a měny v nejmenších jednotkách → „Čeká na vyřízení“ + poznámka | ✅ |
| 8 | Dvojí stržení peněz při opakovaném pokusu | předchozí PaymentIntent se zruší; pokud už prošel, nový se nevytvoří | ✅ |
| 9 | Souběh návratu, webhooku a cronu | atomický zámek objednávky (unikátní `option_name`), při kolizi 409, takže Stripe zopakuje doručení; zaseknutý zámek se po 60 s uvolní | ✅ |
| 10 | Open redirect / phishing přes odpověď API | zákazník je přesměrován jen na `https://*.stripe.com` / `*.paypal.com` (bez userinfo a portu) | ✅ |
| 11 | Path / query injection do Stripe API | cesty jen z pevných řetězců a ID ověřených regexem; pevná základní URL `api.stripe.com`, bez přesměrování | ✅ |
| 12 | Stored XSS přes důvod sporu nebo chybovou hlášku ze Stripe | `sanitize_text_field` + escapování výstupu WooCommerce | ✅ |
| 13 | DoS velkým tělem webhooku | limit 256 KB, a to ještě před dekódováním JSON i výpočtem HMAC | ✅ (revize kódu) |
| 14 | Zásah do plateb kartou nebo Klarnou pluginu Stripe Gateway | zpracovávají se jen PaymentIntenty s `bspp=1` a platným tokenem; endpointy pluginu Stripe Gateway se nemažou | ✅ |
| 15 | Refundace zapsaná dvakrát nebo nad rámec objednávky | mapa refundací Stripe → WC, příznak `bspp_source=woocommerce`, kontrola zbývající částky | ✅ |
| 16 | CSRF na „Nastavit znovu“ | nonce + oprávnění `manage_woocommerce` | ✅ (revize kódu) |
| 18 | Únik vlastního API klíče v administraci | pole typu password s prázdnou hodnotou, zobrazí se jen prefix a poslední 4 znaky; validace formátu a režimu (`rk_/sk_` + `live/test`); prázdné pole klíč nepřepíše | ✅ |
| 19 | Použití zapomenutých klíčů deaktivovaného pluginu Stripe | klíče pluginu Stripe se čtou jen tehdy, když je plugin aktivní | ✅ |
| 20 | XSS přes URL loga | `esc_url`, jen https, pevné atributy; injektované atributy se odfiltrují (test) | ✅ |
| 17 | Únik tajemství | tajné klíče webhooku jsou v neautoloadovaných options, nikdy se nezobrazují ani nelogují; klíč objednávky se do metadat Stripe neposílá (posílá se jen HMAC) | ✅ |

## Zbytková rizika a doporučení
- **Návratová URL obsahuje klíč objednávky** (standard WooCommerce i pluginu Stripe Gateway). Stripe ho vidí v `return_url` PaymentIntentu. Riziko je nízké.
- **Účet se Stripe Dashboardem**: kdo má přístup do Stripe, může refundovat a refundace se propíše do WooCommerce. To je záměr. Doporučuji 2FA a role s nejmenšími právy ve Stripe.
- **Vlastní API klíč** je uložen v options (stejně jako klíče pluginu Stripe). Doporučuji restricted key jen s uvedenými oprávněními, ne plný Secret key.
- **Omezený (restricted) API klíč** bez práva na webhooky: modul to zobrazí v tabulce stavu a funguje dál přes návrat zákazníka a kontrolu na pozadí. Refundace se v tom případě synchronizují jen cronem (30 dní zpětně).
- **WP-Cron** závisí na návštěvnosti. Pro spolehlivou kontrolu na pozadí doporučuji systémový cron (`wp cron event run --due-now` každých 5 minut).
- Testy běží proti věrnému dvojníkovi WordPressu, WooCommerce a Stripe, ne proti živé instanci. **Před ostrým provozem udělejte testovací platbu, refundaci ve Stripe a ideálně testovací spor v testovacím režimu Stripe.**
