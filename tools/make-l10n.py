#!/usr/bin/env python3
"""Generates languages/bombora-stripe-paypal-<locale>.l10n.php from the tables below."""
import os, re, sys
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
src = ''.join(open(os.path.join(ROOT, 'includes', f)).read() for f in sorted(os.listdir(os.path.join(ROOT, 'includes'))) if f.endswith('.php'))
strings = sorted(set(m.replace("\\'", "'") for m in re.findall(r"(?:__|esc_html__)\(\s*'((?:[^'\\]|\\.)*)'\s*,\s*'bombora-stripe-paypal'", src)))

CS = {
'Background check':'Kontrola na pozadí','Debug log':'Ladicí log','Description':'Popis','Enable':'Zapnout',
'Enter a refund amount.':'Zadejte částku k vrácení.',
'Log details to WooCommerce → Status → Logs (source bombora-stripe-paypal). Errors are always logged.':'Zapisovat podrobnosti do WooCommerce → Stav → Logy (zdroj bombora-stripe-paypal). Chyby se zapisují vždy.',
'Mode':'Režim','Offer PayPal (via Stripe) at checkout':'Nabízet PayPal (přes Stripe) v pokladně','Order not found.':'Objednávka nebyla nalezena.',
'PayPal (via Stripe)':'PayPal (přes Stripe)',
'PayPal is not active in your Stripe account, so it is hidden at checkout.':'PayPal není ve vašem účtu Stripe aktivní, proto se v pokladně nezobrazuje.',
'PayPal payments processed by Stripe with the connection of the WooCommerce Stripe Gateway plugin. The customer is redirected to PayPal and back. The Stripe webhook is set up automatically.':'Platby PayPal zpracovává Stripe přes propojení pluginu WooCommerce Stripe Gateway. Zákazník je přesměrován na PayPal a zpět. Webhook Stripe se nastaví automaticky.',
'Refunds: make them in the Stripe Dashboard – they are recorded in the WooCommerce order automatically. A dispute puts the order on hold.':'Refundace: provádějte je ve Stripe Dashboardu – do objednávky ve WooCommerce se zapíšou automaticky. Spor (dispute) přepne objednávku do stavu „Čeká na vyřízení“.',
'Set up again':'Nastavit znovu','Settings':'Nastavení','Stripe connection':'Propojení se Stripe',
'Stripe is not connected in the WooCommerce Stripe Gateway plugin.':'Stripe není propojený v pluginu WooCommerce Stripe Gateway.',
'Stripe plugin':'Plugin Stripe','Stripe rejected the refund.':'Stripe refundaci odmítl.','Stripe webhook for PayPal is set up.':'Webhook Stripe pro PayPal je nastavený.',
'The PayPal payment could not be started. Please try again or choose another payment method.':'Platbu přes PayPal se nepodařilo zahájit. Zkuste to prosím znovu nebo zvolte jinou platební metodu.',
'The PayPal payment was cancelled or declined. Please try again or choose another payment method.':'Platba přes PayPal byla zrušena nebo zamítnuta. Zkuste to prosím znovu nebo zvolte jinou platební metodu.',
'The Stripe webhook could not be set up – see the status table.':'Webhook Stripe se nepodařilo nastavit – viz tabulka stavu.',
'This order has no completed Stripe payment.':'Tato objednávka nemá dokončenou platbu přes Stripe.','Title':'Název',
'We could not verify the PayPal payment. If money was charged, the order will be updated automatically.':'Platbu přes PayPal se nepodařilo ověřit. Pokud byly peníze strženy, objednávka se aktualizuje automaticky.',
'Without a webhook, payments are still confirmed when the customer returns and checked against Stripe every 15 minutes.':'I bez webhooku se platby potvrdí při návratu zákazníka a každých 15 minut se ověřují ve Stripe.',
'WooCommerce Stripe Gateway found':'WooCommerce Stripe Gateway nalezen','WooCommerce Stripe Gateway is not active':'WooCommerce Stripe Gateway není aktivní',
'You are not allowed to do this.':'K této akci nemáte oprávnění.','active':'aktivní','connected':'propojeno','could not be checked':'nepodařilo se ověřit','error:':'chyba:',
'last event: %s':'poslední událost: %s',
'not active – turn on PayPal in Stripe Dashboard → Settings → Payment methods':'neaktivní – zapněte PayPal ve Stripe Dashboardu → Settings → Payment methods',
'not connected – connect Stripe in WooCommerce → Settings → Payments → Stripe':'nepropojeno – propojte Stripe ve WooCommerce → Nastavení → Platby → Stripe',
'not run yet':'zatím neproběhla','not set up yet':'zatím nenastaven','pending approval by Stripe':'čeká na schválení Stripe','set up automatically':'nastaven automaticky','taken from the Stripe plugin':'převzato z pluginu Stripe',
'Needed when the Stripe plugin is connected via “Connect with Stripe” – Stripe does not allow PayPal for keys of that app. Stripe Dashboard → Developers → API keys → Create restricted key with: PaymentIntents Write, Refunds Write, Disputes Read, Webhook Endpoints Write (or use the Secret key). Leave empty to keep the saved key, enter - to remove it.':'Nutný, když je plugin Stripe propojený přes „Connect with Stripe“ – pro klíče této aplikace Stripe PayPal nepovoluje. Stripe Dashboard → Developers → API keys → Create restricted key s oprávněními: PaymentIntents Write, Refunds Write, Disputes Read, Webhook Endpoints Write (nebo použijte Secret key). Prázdné pole ponechá uložený klíč, zadáním - ho odstraníte.',
"Optional, for the Stripe plugin's test mode (rk_test_… / sk_test_…).":'Volitelné, pro testovací režim pluginu Stripe (rk_test_… / sk_test_…).',
'Own Stripe API key (live)':'Vlastní API klíč Stripe (live)',
'Own Stripe API key (test)':'Vlastní API klíč Stripe (test)',
'Stripe refuses PayPal for the Stripe plugin key (it belongs to the “Connect with Stripe” app). Enter your own API key below – PayPal is hidden at checkout until then.':'Stripe odmítá PayPal s klíčem pluginu Stripe (patří aplikaci „Connect with Stripe“). Zadejte níže vlastní API klíč – do té doby je PayPal v pokladně skrytý.',
'Stripe refuses PayPal for the key of the Stripe plugin’s Connect app. Enter your own Stripe API key in the module settings.':'Stripe odmítá PayPal s klíčem aplikace Connect pluginu Stripe. Zadejte vlastní API klíč Stripe v nastavení modulu.',
'The live key must start with rk_live_ or sk_live_. The previous value was kept.':'Live klíč musí začínat rk_live_ nebo sk_live_. Zůstala původní hodnota.',
'The test key must start with rk_test_ or sk_test_. The previous value was kept.':'Testovací klíč musí začínat rk_test_ nebo sk_test_. Zůstala původní hodnota.',
'connected – key of the Stripe plugin':'propojeno – klíč pluginu Stripe',
'connected – own API key of this module':'propojeno – vlastní API klíč tohoto modulu',
'saved':'uloženo',
'Automatic – same as the WooCommerce Stripe Gateway (live if it is not installed)':'Automaticky – podle pluginu WooCommerce Stripe Gateway (live, pokud není nainstalovaný)',
'Live':'Live',
'Test':'Test',
'No Stripe API key for the current mode – enter it in the module settings.':'Pro aktuální režim chybí API klíč Stripe – zadejte ho v nastavení modulu.',
'Optional, for test mode (rk_test_… / sk_test_…).':'Volitelné, pro testovací režim (rk_test_… / sk_test_…).',
'PayPal payments processed by Stripe with your Stripe API key – works with or without the WooCommerce Stripe Gateway plugin. The customer is redirected to PayPal and back. The Stripe webhook is set up automatically.':'Platby PayPal zpracovává Stripe s vaším API klíčem Stripe – funguje s pluginem WooCommerce Stripe Gateway i bez něj. Zákazník je přesměrován na PayPal a zpět. Webhook Stripe se nastaví automaticky.',
'Restricted key of your Stripe account: Stripe Dashboard → Developers → API keys → Create secret key → Building your own integration → Custom permissions: Payment Intents Write, Payment Methods Write, Charges and Refunds Write, Payment Disputes Read, Webhook Endpoints Write, Accounts Read. The WooCommerce Stripe Gateway plugin is not needed. Leave empty to keep the saved key, enter - to remove it.':'Omezený klíč vašeho účtu Stripe: Stripe Dashboard → Developers → API keys → Create secret key → Building your own integration → Custom permissions: Payment Intents Write, Payment Methods Write, Charges and Refunds Write, Payment Disputes Read, Webhook Endpoints Write, Accounts Read. Plugin WooCommerce Stripe Gateway není potřeba. Prázdné pole ponechá uložený klíč, zadáním - ho odstraníte.',
'Stripe API key (live)':'API klíč Stripe (live)',
'Stripe API key (test)':'API klíč Stripe (test)',
'WooCommerce Stripe Gateway found (not required)':'WooCommerce Stripe Gateway nalezen (není nutný)',
'no API key – enter your Stripe API key below':'chybí API klíč – zadejte níže API klíč Stripe',
'not installed – not required':'nenainstalován – není nutný',
'set in this module':'nastaveno v tomto modulu',
}
DE = {
'Background check':'Hintergrundprüfung','Debug log':'Debug-Log','Description':'Beschreibung','Enable':'Aktivieren',
'Enter a refund amount.':'Bitte geben Sie einen Erstattungsbetrag ein.',
'Log details to WooCommerce → Status → Logs (source bombora-stripe-paypal). Errors are always logged.':'Details unter WooCommerce → Status → Logs protokollieren (Quelle bombora-stripe-paypal). Fehler werden immer protokolliert.',
'Mode':'Modus','Offer PayPal (via Stripe) at checkout':'PayPal (über Stripe) an der Kasse anbieten','Order not found.':'Bestellung nicht gefunden.',
'PayPal (via Stripe)':'PayPal (über Stripe)',
'PayPal is not active in your Stripe account, so it is hidden at checkout.':'PayPal ist in Ihrem Stripe-Konto nicht aktiv und wird daher an der Kasse ausgeblendet.',
'PayPal payments processed by Stripe with the connection of the WooCommerce Stripe Gateway plugin. The customer is redirected to PayPal and back. The Stripe webhook is set up automatically.':'PayPal-Zahlungen werden über die Verbindung des Plugins WooCommerce Stripe Gateway von Stripe abgewickelt. Der Kunde wird zu PayPal und zurück weitergeleitet. Der Stripe-Webhook wird automatisch eingerichtet.',
'Refunds: make them in the Stripe Dashboard – they are recorded in the WooCommerce order automatically. A dispute puts the order on hold.':'Erstattungen: im Stripe-Dashboard vornehmen – sie werden automatisch in der WooCommerce-Bestellung erfasst. Eine Zahlungsanfechtung setzt die Bestellung auf „In Wartestellung“.',
'Set up again':'Neu einrichten','Settings':'Einstellungen','Stripe connection':'Stripe-Verbindung',
'Stripe is not connected in the WooCommerce Stripe Gateway plugin.':'Stripe ist im Plugin WooCommerce Stripe Gateway nicht verbunden.',
'Stripe plugin':'Stripe-Plugin','Stripe rejected the refund.':'Stripe hat die Erstattung abgelehnt.','Stripe webhook for PayPal is set up.':'Der Stripe-Webhook für PayPal ist eingerichtet.',
'The PayPal payment could not be started. Please try again or choose another payment method.':'Die PayPal-Zahlung konnte nicht gestartet werden. Bitte versuchen Sie es erneut oder wählen Sie eine andere Zahlungsart.',
'The PayPal payment was cancelled or declined. Please try again or choose another payment method.':'Die PayPal-Zahlung wurde abgebrochen oder abgelehnt. Bitte versuchen Sie es erneut oder wählen Sie eine andere Zahlungsart.',
'The Stripe webhook could not be set up – see the status table.':'Der Stripe-Webhook konnte nicht eingerichtet werden – siehe Statustabelle.',
'This order has no completed Stripe payment.':'Diese Bestellung hat keine abgeschlossene Stripe-Zahlung.','Title':'Titel',
'We could not verify the PayPal payment. If money was charged, the order will be updated automatically.':'Die PayPal-Zahlung konnte nicht bestätigt werden. Falls Geld abgebucht wurde, wird die Bestellung automatisch aktualisiert.',
'Without a webhook, payments are still confirmed when the customer returns and checked against Stripe every 15 minutes.':'Auch ohne Webhook werden Zahlungen bei der Rückkehr des Kunden bestätigt und alle 15 Minuten mit Stripe abgeglichen.',
'WooCommerce Stripe Gateway found':'WooCommerce Stripe Gateway gefunden','WooCommerce Stripe Gateway is not active':'WooCommerce Stripe Gateway ist nicht aktiv',
'You are not allowed to do this.':'Sie haben keine Berechtigung für diese Aktion.','active':'aktiv','connected':'verbunden','could not be checked':'konnte nicht geprüft werden','error:':'Fehler:',
'last event: %s':'letztes Ereignis: %s',
'not active – turn on PayPal in Stripe Dashboard → Settings → Payment methods':'nicht aktiv – aktivieren Sie PayPal im Stripe-Dashboard → Settings → Payment methods',
'not connected – connect Stripe in WooCommerce → Settings → Payments → Stripe':'nicht verbunden – verbinden Sie Stripe unter WooCommerce → Einstellungen → Zahlungen → Stripe',
'not run yet':'noch nicht ausgeführt','not set up yet':'noch nicht eingerichtet','pending approval by Stripe':'wartet auf Freigabe durch Stripe','set up automatically':'automatisch eingerichtet','taken from the Stripe plugin':'aus dem Stripe-Plugin übernommen',
'Needed when the Stripe plugin is connected via “Connect with Stripe” – Stripe does not allow PayPal for keys of that app. Stripe Dashboard → Developers → API keys → Create restricted key with: PaymentIntents Write, Refunds Write, Disputes Read, Webhook Endpoints Write (or use the Secret key). Leave empty to keep the saved key, enter - to remove it.':'Erforderlich, wenn das Stripe-Plugin über „Connect with Stripe“ verbunden ist – für Schlüssel dieser App erlaubt Stripe kein PayPal. Stripe-Dashboard → Developers → API keys → Create restricted key mit: PaymentIntents Write, Refunds Write, Disputes Read, Webhook Endpoints Write (oder den Secret key verwenden). Leer lassen, um den gespeicherten Schlüssel zu behalten; - eingeben, um ihn zu entfernen.',
"Optional, for the Stripe plugin's test mode (rk_test_… / sk_test_…).":'Optional, für den Testmodus des Stripe-Plugins (rk_test_… / sk_test_…).',
'Own Stripe API key (live)':'Eigener Stripe-API-Schlüssel (live)',
'Own Stripe API key (test)':'Eigener Stripe-API-Schlüssel (Test)',
'Stripe refuses PayPal for the Stripe plugin key (it belongs to the “Connect with Stripe” app). Enter your own API key below – PayPal is hidden at checkout until then.':'Stripe lehnt PayPal mit dem Schlüssel des Stripe-Plugins ab (er gehört zur App „Connect with Stripe“). Geben Sie unten einen eigenen API-Schlüssel ein – bis dahin ist PayPal an der Kasse ausgeblendet.',
'Stripe refuses PayPal for the key of the Stripe plugin’s Connect app. Enter your own Stripe API key in the module settings.':'Stripe lehnt PayPal mit dem Schlüssel der Connect-App des Stripe-Plugins ab. Geben Sie in den Moduleinstellungen einen eigenen Stripe-API-Schlüssel ein.',
'The live key must start with rk_live_ or sk_live_. The previous value was kept.':'Der Live-Schlüssel muss mit rk_live_ oder sk_live_ beginnen. Der bisherige Wert wurde beibehalten.',
'The test key must start with rk_test_ or sk_test_. The previous value was kept.':'Der Testschlüssel muss mit rk_test_ oder sk_test_ beginnen. Der bisherige Wert wurde beibehalten.',
'connected – key of the Stripe plugin':'verbunden – Schlüssel des Stripe-Plugins',
'connected – own API key of this module':'verbunden – eigener API-Schlüssel dieses Moduls',
'saved':'gespeichert',
'Automatic – same as the WooCommerce Stripe Gateway (live if it is not installed)':'Automatisch – wie WooCommerce Stripe Gateway (live, falls nicht installiert)',
'Live':'Live',
'Test':'Test',
'No Stripe API key for the current mode – enter it in the module settings.':'Für den aktuellen Modus fehlt ein Stripe-API-Schlüssel – bitte in den Moduleinstellungen eingeben.',
'Optional, for test mode (rk_test_… / sk_test_…).':'Optional, für den Testmodus (rk_test_… / sk_test_…).',
'PayPal payments processed by Stripe with your Stripe API key – works with or without the WooCommerce Stripe Gateway plugin. The customer is redirected to PayPal and back. The Stripe webhook is set up automatically.':'PayPal-Zahlungen werden mit Ihrem Stripe-API-Schlüssel über Stripe abgewickelt – mit oder ohne Plugin WooCommerce Stripe Gateway. Der Kunde wird zu PayPal und zurück weitergeleitet. Der Stripe-Webhook wird automatisch eingerichtet.',
'Restricted key of your Stripe account: Stripe Dashboard → Developers → API keys → Create secret key → Building your own integration → Custom permissions: Payment Intents Write, Payment Methods Write, Charges and Refunds Write, Payment Disputes Read, Webhook Endpoints Write, Accounts Read. The WooCommerce Stripe Gateway plugin is not needed. Leave empty to keep the saved key, enter - to remove it.':'Eingeschränkter Schlüssel Ihres Stripe-Kontos: Stripe-Dashboard → Developers → API keys → Create secret key → Building your own integration → Custom permissions: Payment Intents Write, Payment Methods Write, Charges and Refunds Write, Payment Disputes Read, Webhook Endpoints Write, Accounts Read. Das Plugin WooCommerce Stripe Gateway wird nicht benötigt. Leer lassen, um den gespeicherten Schlüssel zu behalten; - eingeben, um ihn zu entfernen.',
'Stripe API key (live)':'Stripe-API-Schlüssel (live)',
'Stripe API key (test)':'Stripe-API-Schlüssel (Test)',
'WooCommerce Stripe Gateway found (not required)':'WooCommerce Stripe Gateway gefunden (nicht erforderlich)',
'no API key – enter your Stripe API key below':'kein API-Schlüssel – geben Sie unten Ihren Stripe-API-Schlüssel ein',
'not installed – not required':'nicht installiert – nicht erforderlich',
'set in this module':'in diesem Modul festgelegt',
}
CUSTOMER = ['The PayPal payment could not be started. Please try again or choose another payment method.','The PayPal payment was cancelled or declined. Please try again or choose another payment method.','We could not verify the PayPal payment. If money was charged, the order will be updated automatically.','PayPal (via Stripe)']
NL = dict(zip(CUSTOMER, ['De PayPal-betaling kon niet worden gestart. Probeer het opnieuw of kies een andere betaalmethode.','De PayPal-betaling is geannuleerd of geweigerd. Probeer het opnieuw of kies een andere betaalmethode.','We konden de PayPal-betaling niet verifiëren. Als er geld is afgeschreven, wordt de bestelling automatisch bijgewerkt.','PayPal (via Stripe)']))
SK = dict(zip(CUSTOMER, ['Platbu cez PayPal sa nepodarilo spustiť. Skúste to prosím znova alebo zvoľte inú platobnú metódu.','Platba cez PayPal bola zrušená alebo zamietnutá. Skúste to prosím znova alebo zvoľte inú platobnú metódu.','Platbu cez PayPal sa nepodarilo overiť. Ak boli peniaze stiahnuté, objednávka sa aktualizuje automaticky.','PayPal (cez Stripe)']))
FR = dict(zip(CUSTOMER, ['Le paiement PayPal n’a pas pu être lancé. Veuillez réessayer ou choisir un autre moyen de paiement.','Le paiement PayPal a été annulé ou refusé. Veuillez réessayer ou choisir un autre moyen de paiement.','Nous n’avons pas pu vérifier le paiement PayPal. Si un montant a été débité, la commande sera mise à jour automatiquement.','PayPal (via Stripe)']))
LOCALES = {
 'cs_CZ': (CS, 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;'),
 'sk_SK': (SK, 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;'),
 'de_DE': (DE, 'nplurals=2; plural=n != 1;'),
 'de_AT': (DE, 'nplurals=2; plural=n != 1;'),
 'de_DE_formal': (DE, 'nplurals=2; plural=n != 1;'),
 'nl_NL': (NL, 'nplurals=2; plural=n != 1;'),
 'fr_FR': (FR, 'nplurals=2; plural=n > 1;'),
}
missing = [s for s in strings if s not in CS or s not in DE]
if missing:
    print('Missing translations:', missing); sys.exit(1)
def q(s): return "'" + s.replace('\\', '\\\\').replace("'", "\\'") + "'"
for loc, (table, plural) in LOCALES.items():
    msgs = ','.join(f'{q(k)}=>{q(v)}' for k, v in sorted(table.items()) if k in strings)
    out = f"<?php\nreturn array(\n\t'domain' => 'bombora-stripe-paypal',\n\t'plural-forms' => {q(plural)},\n\t'language' => '{loc}',\n\t'messages' => array({msgs}),\n);\n"
    open(os.path.join(ROOT, 'languages', f'bombora-stripe-paypal-{loc}.l10n.php'), 'w').write(out)
print(f'{len(strings)} strings, {len(LOCALES)} locales')
