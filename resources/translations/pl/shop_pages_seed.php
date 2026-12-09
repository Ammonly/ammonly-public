<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'seed_page_terms_slug'    => 'regulamin',
    'seed_page_terms_title'   => 'Regulamin sklepu internetowego',
    'seed_page_terms_excerpt' => 'Ogólne warunki składania zamówień, realizacji płatności i dostaw, '
        . 'prawa odstąpienia od umowy w 14 dni oraz sprzedaży B2B.',
    'seed_page_terms_content' => '<div class="shop-cms-legal">'
        . '<h2>1. Postanowienia ogólne i dane Sprzedawcy</h2>'
        . '<p>Niniejszy Regulamin określa zasady korzystania ze sklepu internetowego, składania zamówień '
        . 'detalicznych (B2C) oraz hurtowych (B2B), a także tryb postępowania reklamacyjnego. Dane identyfikacyjne '
        . 'Sprzedawcy pobierane są bezpośrednio z ustawień sklepu:</p>'
        . '{{ plugin:store_identity }}'
        . '<h2>2. Składanie zamówień i zawarcie umowy sprzedaży</h2>'
        . '<p>Zamówienia można składać całodobowo za pośrednictwem koszyka internetowego lub matrycy szybkich '
        . 'zamówień B2B. Wszystkie ceny prezentowane w katalogu zawierają podatek VAT (kwoty brutto i netto). '
        . 'Przed złożeniem zamówienia Klient otrzymuje pełne podsumowanie kosztów produktów oraz dostawy i '
        . 'potwierdza zapoznanie się z niniejszym Regulaminem.</p>'
        . '<h2>3. Metody płatności i realizacja dostawy</h2>'
        . '<p>Obsługiwane formy płatności oraz aktualny cennik przewoźników prezentowane są w procesie zamówienia '
        . 'oraz na stronie <a href="/shop/dostawa-i-platnosci">Dostawa i płatności</a>. Faktury VAT wystawiane są '
        . 'automatycznie w formie elektronicznej i udostępniane w Panelu Klienta.</p>'
        . '<h2>4. Prawo odstąpienia od umowy (14 dni — Konsumenci)</h2>'
        . '<p>Konsument oraz Przedsiębiorca na prawach konsumenta ma prawo odstąpić od umowy zawartej na odległość '
        . 'w terminie <strong>14 dni kalendarzowych</strong> od dnia objęcia przesyłki w posiadanie bez podawania '
        . 'przyczyny. Zgłoszenie można wysłać wygodnie przez stronę '
        . '<a href="/shop/zwroty-i-reklamacje">Zwroty i reklamacje</a>.</p>'
        . '<h2>5. Reklamacje z tytułu niezgodności towaru z umową oraz współpraca B2B</h2>'
        . '<p>Sprzedawca odpowiada za zgodność towaru z umową zgodnie z obowiązującymi przepisami prawa. Reklamacje '
        . 'rozpatrywane są w terminie do 14 dni kalendarzowych od daty otrzymania zgłoszenia. W relacjach B2B '
        . 'warunki handlowe i SLA mogą być uzupełnione indywidualną umową ramową.</p>'
        . '</div>',

    'seed_page_returns_slug'    => 'zwroty-i-reklamacje',
    'seed_page_returns_title'   => 'Zwroty i reklamacje (RMA)',
    'seed_page_returns_excerpt' => 'Instrukcja zwrotu towaru w ciągu 14 dni, zgłaszania reklamacji gwarancyjnych '
        . 'oraz śledzenia statusu RMA online.',
    'seed_page_returns_content' => '<div class="shop-cms-legal">'
        . '<h2>1. Zwrot konsumencki w terminie 14 dni</h2>'
        . '<ol>'
        . '<li>Prześlij oświadczenie o odstąpieniu od umowy lub anulowaniu zamówienia wiadomością e-mail '
        . 'z numerem zamówienia na adres działu obsługi wskazany poniżej w ciągu 14 dni od odebrania paczki.'
        . '</li>'
        . '<li>Zabezpiecz zwracany produkt i dołącz wygenerowany numer zgłoszenia RMA.</li>'
        . '<li>Zwrot płatności realizujemy niezwłocznie, nie później niż w ciągu 14 dni kalendarzowych, tą samą '
        . 'metodą płatności.</li>'
        . '</ol>'
        . '<h2>2. Zgłoszenia reklamacyjne i serwisowe</h2>'
        . '<p>W przypadku stwierdzenia wady produktu lub uszkodzenia transportowego zarejestruj zgłoszenie w sekcji '
        . '<a href="/shop/account/complaints">Panel Klienta &rarr; Reklamacje</a>. Na każde zgłoszenie odpowiadamy '
        . 'w terminie do 14 dni kalendarzowych.</p>'
        . '<h2>3. Adres do zwrotów i dział obsługi posprzedażowej</h2>'
        . '{{ plugin:store_identity }}'
        . '</div>',

    'seed_page_shipping_slug'    => 'dostawa-i-platnosci',
    'seed_page_shipping_title'   => 'Dostawa i płatności',
    'seed_page_shipping_excerpt' => 'Aktualne koszty wysyłki, próg darmowej dostawy, czas kompletacji '
        . 'oraz obsługiwane metody płatności B2C i B2B.',
    'seed_page_shipping_content' => '<div class="shop-cms-legal">'
        . '<h2>Koszty dostawy i dostępne formy płatności</h2>'
        . '<p>Wszystkie przesyłki są ubezpieczone i monitorowane na każdym etapie doręczenia. Poniższa tabela '
        . 'prezentuje aktualne stawki dostawy oraz metody płatności skonfigurowane w naszym sklepie:</p>'
        . '{{ plugin:shipping_payment_matrix }}'
        . '<h2>Czas realizacji i rozliczenia B2B</h2>'
        . '<p>Zamówienia na produkty dostępne w magazynie kompletujemy w ciągu 24 godzin w dni robocze. Elektroniczne '
        . 'faktury VAT (w tym weryfikacja EU VIES dla dostaw wewnątrzwspólnotowych) generowane są automatycznie.</p>'
        . '</div>',

    'seed_page_about_slug'    => 'o-nas',
    'seed_page_about_title'   => 'O sklepie',
    'seed_page_about_excerpt' => 'Informacje o naszym sklepie internetowym, standardach obsługi zamówień '
        . 'oraz możliwościach współpracy detalicznej i B2B.',
    'seed_page_about_content' => '<div class="shop-cms-legal">'
        . '<h2>Nowoczesna platforma sprzedaży zintegrowana z ekosystemem CRM</h2>'
        . '<p>Witamy w naszym sklepie internetowym. Łączymy bieżącą dostępność magazynową, automatyczne fakturowanie '
        . 'VAT, wygodne zakupy detaliczne (B2C) oraz hurtowy panel zamówień dla firm (B2B).</p>'
        . '<ul>'
        . '<li><strong>Przejrzyste ceny i dyrektywa Omnibus</strong> — aktualne stany magazynowe oraz informacja o '
        . 'najniższej cenie z 30 dni przed obniżką.</li>'
        . '<li><strong>Szybka matryca zamówień B2B</strong> — hurtowe dodawanie wielu indeksów SKU oraz automatyczna '
        . 'weryfikacja numerów NIP / EU VIES.</li>'
        . '<li><strong>Samoobsługowy Panel Klienta</strong> — faktury PDF, historia zamówień oraz elektroniczne '
        . 'zgłoszenia zwrotów i reklamacji RMA.</li>'
        . '</ul>'
        . '<h2>Dane rejestrowe i kontaktowe</h2>'
        . '{{ plugin:store_identity }}'
        . '</div>',

    'seed_page_contact_slug'    => 'kontakt',
    'seed_page_contact_title'   => 'Kontakt i Biuro Obsługi Klienta',
    'seed_page_contact_excerpt' => 'Bezpośredni kontakt z obsługą sklepu, dane rejestrowe firmy '
        . 'oraz interaktywny formularz zapytania.',
    'seed_page_contact_content' => '<div class="shop-cms-legal">'
        . '<p>Masz pytanie dotyczące specyfikacji produktu, statusu realizacji zamówienia lub indywidualnej wyceny '
        . 'B2B? Skontaktuj się z nami telefonicznie, mailowo lub wyślij wiadomość przez poniższy formularz.</p>'
        . '{{ plugin:store_identity }}'
        . '<div class="mt-4">{{ plugin:contact_form }}</div>'
        . '</div>',

    'seed_page_faq_slug'    => 'faq',
    'seed_page_faq_title'   => 'Najczęściej zadawane pytania (FAQ)',
    'seed_page_faq_excerpt' => 'Odpowiedzi na najczęstsze pytania dotyczące składania zamówień, faktur VAT, '
        . 'dostawy, kont B2B oraz zwrotów.',
    'seed_page_faq_content' => '<div class="shop-cms-legal">'
        . '<h2>1. Czy muszę zakładać konto, aby złożyć zamówienie?</h2>'
        . '<p>Nie — zakupy możesz sfinalizować bez rejestracji lub jednym kliknięciem utworzyć konto Klienta, aby '
        . 'pobierać faktury PDF, sprawdzać historię zamówień i zgłaszać zwroty RMA online.</p>'
        . '<h2>2. Jak otrzymać fakturę VAT na firmę (B2B)?</h2>'
        . '<p>W formularzu zamówienia wybierz opcję <strong>Zakup na firmę (B2B)</strong> i podaj numer NIP (lub '
        . 'EU VAT). Faktura VAT zostanie wygenerowana automatycznie i udostępniona w Panelu Klienta.</p>'
        . '<h2>3. Od jakiej kwoty obowiązuje darmowa dostawa?</h2>'
        . '<p>Standardowa wysyłka kurierska oraz do automatów paczkowych jest bezpłatna po przekroczeniu progu '
        . 'darmowej dostawy widocznego w koszyku oraz na stronie '
        . '<a href="/shop/dostawa-i-platnosci">Dostawa i płatności</a>.</p>'
        . '<h2>4. Jak zgłosić zwrot lub reklamację produktu?</h2>'
        . '<p>Szczegółową instrukcję znajdziesz na stronie '
        . '<a href="/shop/zwroty-i-reklamacje">Zwroty i reklamacje</a>: odstąpienie od umowy oraz anulowanie '
        . 'zamówienia zgłaszane są mailowo, a reklamacje wad w '
        . '<a href="/shop/account/complaints">Panel Klienta &rarr; Reklamacje</a>.</p>'
        . '</div>',

    'seed_widget_announcement_json' => '{"pill_text":"B2C & B2B","pill_icon":"bi bi-stars",'
        . '"message":"Darmowa dostawa standardowa dla zamówień od 250 PLN","message_icon":"bi bi-truck",'
        . '"cta_label":"Przeglądaj katalog","cta_url":"/shop/products"}',
    'seed_widget_hero_json' => '{"badge_lead":"Sklep Internetowy & Portal B2B","badge_tag":"B2C & B2B",'
        . '"title_lead":"Produkty i usługi","title_accent":"zintegrowane z CRM",'
        . '"subtitle":"Szybka realizacja zamówień, automatyczne faktury VAT, bieżące stany magazynowe i ceny B2B.",'
        . '"primary_cta_label":"Przejdź do oferty","primary_cta_url":"/shop/products",'
        . '"secondary_cta_label":"Kategorie","secondary_cta_url":"#kategorie",'
        . '"metrics":[{"value":"24h","label":"Szybka wysyłka"},{"value":"B2B & B2C","label":"Faktury VAT"},'
        . '{"value":"14 dni","label":"Zwroty RMA online"}]}',
    'seed_widget_pillars_json' => '{"columns":4,"pillars":['
        . '{"icon":"bi bi-truck","title":"Szybka wysyłka","description":"Kurier i automaty paczkowe z monitoringiem"},'
        . '{"icon":"bi bi-receipt-cutoff","title":"Automatyczne faktury VAT","description":"Rozliczenia B2C i VIES"},'
        . '{"icon":"bi bi-arrow-return-left","title":"14 dni na zwrot","description":"Wygodny kreator RMA online"},'
        . '{"icon":"bi bi-headset","title":"Wsparcie ekspertów","description":"Formularz kontaktowy i czat"}]}',
    'seed_widget_footer_about_json' => '{"html":"<p class=\\"small shop-text-muted lh-base mb-3\\">'
        . 'Nowoczesny sklep internetowy B2C i B2B zintegrowany z ekosystemem Ammonly CRM — automatyczne faktury VAT, '
        . 'panel klienta oraz przejrzysta obsługa zwrotów RMA.</p>"}',
];
