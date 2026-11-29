<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'predefined_library' => 'Biblioteka gotowych widżetów',
    'kpi_metric_card' => 'Karta wskaźnika KPI',
    'widget_wizard_subtitle' => 'Wybierz gotowy widżet statystyk z biblioteki lub zbuduj własne KPI, wykres lub listę',
    'select_catalog_widget' => 'Wybierz gotowy widżet z biblioteki',
    'search_widget_library' => 'Szukaj widżetów, wskaźników, modułów...',
    'tab_name' => 'Nazwa zakładki',
    'grid_tab_name_placeholder' => 'np. Bezpieczeństwo i sesje',
    'tab_options' => 'Opcje zakładki',
    'destination_tab' => 'Docelowa zakładka',
    'share_tab_with_tier_users' => 'Udostępnij tę zakładkę innym użytkownikom w tej warstwie',
    'icon_grid_layout' => 'Układ siatki',
    'icon_analytics_charts' => 'Analityka i wykresy',
    'icon_kpi_overview' => 'Wskaźniki KPI',
    'icon_security_auth' => 'Bezpieczeństwo i logowania',
    'icon_users_sessions' => 'Użytkownicy i sesje',
    'icon_traffic_geo' => 'Ruch i kraje (GeoIP)',
    'icon_live_activity' => 'Aktywność na żywo',
    'live_widget_filter_title' => 'Konfiguruj filtry widżetu na żywo',
    'live_widget_filter_subtitle' =>
        'Przefiltruj rekordy za pomocą kolumn lub dynamicznych tokenów @, a następnie zastosuj',
    'open_filtered_list' => 'Otwórz pasujące rekordy',
    'Guest Activity Logs' => 'Logi aktywności gości',
    'Audit: Domain Actions' => 'Audyt: Akcje domenowe',
    'Security & Authentication' => 'Bezpieczeństwo i uwierzytelnianie',
    'Storefront Analytics' => 'Analityka sklepu',
    'General & Productivity' => 'Ogólne i produktywność',
    'Active Sessions Now' => 'Aktywne sesje teraz',
    'Unique Logged-In Users (30d)' => 'Unikalni zalogowani użytkownicy (30 dni)',
    'Failed Login Attempts (30d)' => 'Nieudane próby logowania (30 dni)',
    'Average Session Duration' => 'Średni czas trwania sesji',
    'MFA-Verified Logins (30d)' => 'Logowania zweryfikowane MFA (30 dni)',
    'Guest Visits (30d)' => 'Wizyty gości (30 dni)',
    'Logins Over Time (Success vs Failed)' => 'Logowania w czasie (udane vs odrzucone)',
    'Failed Logins by Reason' => 'Nieudane logowania wg przyczyny',
    'Logins by Authentication Method' => 'Logowania wg metody uwierzytelnienia',
    'Peak Login Hours (00:00-23:00)' => 'Godziny szczytu logowań (00:00-23:00)',
    'Most Active Logged-In Users' => 'Najaktywniejsi zalogowani użytkownicy',
    'Sessions by Termination Reason' => 'Sesje wg powodu zakończenia',
    'Sessions by Device Type' => 'Sesje wg typu urządzenia',
    'Logins by Browser Family' => 'Logowania wg przeglądarki',
    'Logins by Operating System' => 'Logowania wg systemu operacyjnego',
    'Logins by Country (GeoIP)' => 'Logowania wg kraju (GeoIP)',
    'CRM Logins by Organization Unit' => 'Logowania CRM wg działu / struktury',
    'Panel Logins by Organization Unit' => 'Logowania Panelu wg struktury organizacyjnej',
    'Portal Logins by Customer Company' => 'Logowania Helpdesk wg firmy klienta',
    'Storefront Logins: B2C vs B2B Customers' => 'Logowania sklepu: Klienci B2C vs B2B',
    'Guest Traffic by Page Category' => 'Ruch gości wg kategorii strony',
    'Top Visited Public Pages (Guests)' => 'Najczęściej odwiedzane strony publiczne (Goście)',
    'External Traffic Sources (Referrer Hosts)' => 'Zewnętrzne źródła ruchu (Domeny odsyłające)',
    'Guest Traffic: Human Visitors vs Bots' => 'Ruch gości: Użytkownicy vs Boty',
    'Live Active User Sessions' => 'Aktywne sesje użytkowników na żywo',
    'Geographic Map of Logins (GeoIP)' => 'Mapa geograficzna logowań (GeoIP)',
    'User Sessions Over Time (Active vs Ended)' => 'Sesje użytkowników w czasie (aktywne vs zakończone)',
    'Guest Campaigns & UTM Sources' => 'Kampanie i źródła UTM gości',
    'REST API Traffic by HTTP Status' => 'Ruch REST API wg kodów statusu HTTP',
    'Audit Operations by Module' => 'Operacje audytowe wg modułu',
    'Interactive point map of login and session locations resolved from IP GeoIP cache' =>
        'Interaktywna mapa punktowa lokalizacji logowań i sesji na podstawie pamięci GeoIP',
    'Daily timeline of user sessions grouped by current status and termination reason' =>
        'Dzienna oś czasu sesji użytkowników z podziałem na aktywne oraz powód zakończenia',
    'Top UTM marketing sources and campaign tags recorded on public guest visits' =>
        'Najczęstsze źródła marketingowe UTM i kampanie zarejestrowane w wizytach gości',
    'Distribution of REST and HTMX API requests grouped by HTTP response status code' =>
        'Rozkład zapytań REST oraz HTMX API zgrupowany według kodu odpowiedzi HTTP',
    'Executed domain actions, exports, and audit operations grouped by module' =>
        'Wykonane akcje domenowe, eksporty oraz operacje audytowe według modułu',
    'save_column_filter_title' => 'Zapisz aktywne filtry kolumnowe jako widok',
    'save_column_filter_name_label' => 'Nazwa widoku filtra',
    'save_column_filter_name_placeholder' => 'np. Nieudane logowania (ostatnie 7 dni)',
    'share_filter_with_tier_users' => 'Udostępnij ten filtr wszystkim użytkownikom w tej warstwie',
    'kpi_unit_suffix' => 'Jednostka / sufiks wartości (opcjonalnie)',
    'kpi_invert_delta' => 'Traktuj wzrost jako negatywny (np. błędy, nieudane logowania)',
    'Currently active authenticated user sessions in this tier' =>
        'Aktualnie aktywne sesje zalogowanych użytkowników w tej warstwie',
    'Distinct users who signed in successfully during the selected period' =>
        'Unikalni użytkownicy, którzy zalogowali się pomyślnie w wybranym okresie',
    'Rejected authentication attempts across passwords, MFA, and rate limits' =>
        'Odrzucone próby uwierzytelnienia (hasło, MFA, blokada konta, limit prób)',
    'Average duration of completed user sessions in this tier' =>
        'Średni czas trwania zakończonych sesji użytkowników w tej warstwie',
    'Successful sign-ins verified with a second factor (TOTP, WebAuthn, or recovery code)' =>
        'Udane logowania potwierdzone drugim składnikiem (TOTP, WebAuthn lub kod zapasowy)',
    'Unauthenticated human page visits recorded in this tier (excluding bots)' =>
        'Niezalogowane wizyty użytkowników zarejestrowane w tej warstwie (z pominięciem botów)',
    'Daily timeline comparing successful sign-ins against failed login attempts' =>
        'Dzienna oś czasu porównująca udane logowania z nieudanymi próbami',
    'Breakdown of failed sign-ins by reason (bad password, invalid MFA, locked account, rate limit)' =>
        'Podział odrzuconych logowań wg przyczyny (błędne hasło, kod MFA, blokada, limit prób)',
    'Share of password, TOTP, Passkey/WebAuthn, and SSO sign-ins' =>
        'Udział logowań hasłem, TOTP, kluczem Passkey/WebAuthn oraz SSO',
    'Hourly distribution of successful user sign-ins across the day' =>
        'Godzinowy rozkład udanych logowań użytkowników w ciągu doby',
    'Ranking of users with the highest number of sign-ins in this tier' =>
        'Ranking użytkowników z największą liczbą logowań w tej warstwie',
    'How user sessions ended: explicit logout, idle expiry, admin revoke, or rotation' =>
        'Sposób zakończenia sesji: wylogowanie, wygaśnięcie bezczynności, unieważnienie lub rotacja',
    'Desktop, mobile, tablet, API client, and bot session share' =>
        'Udział sesji z komputerów, telefonów, tabletów, klientów API oraz botów',
    'Browser family breakdown of successful sign-ins' => 'Podział udanych logowań według rodziny przeglądarki',
    'Operating system breakdown of successful sign-ins' => 'Podział udanych logowań według systemu operacyjnego',
    'Geographic distribution of successful sign-ins by ISO country code' =>
        'Rozkład geograficzny udanych logowań według kodu kraju ISO',
    'Sign-in activity grouped by CRM user department / organization structure' =>
        'Aktywność logowań w CRM zgrupowana według działu w strukturze organizacyjnej',
    'Control-plane sign-in activity grouped by administrator organization unit' =>
        'Aktywność logowań w Panelu zgrupowana według jednostki organizacyjnej',
    'Helpdesk support portal sign-ins grouped by customer company' =>
        'Logowania w portalu wsparcia Helpdesk zgrupowane według firmy klienta',
    'Storefront customer sign-ins split between individual B2C and business B2B accounts' =>
        'Logowania klientów sklepu z podziałem na konta indywidualne B2C i firmowe B2B',
    'Unauthenticated visitor activity grouped by route category (login, storefront, catalog, cart, portal)' =>
        'Aktywność niezalogowanych gości wg kategorii (logowanie, sklep, katalog, koszyk, portal)',
    'Most frequently visited public URLs by unauthenticated visitors' =>
        'Najczęściej otwierane publiczne adresy URL przez niezalogowanych odwiedzających',
    'Top external referrer domains bringing unauthenticated visitors' =>
        'Najpopularniejsze zewnętrzne domeny odsyłające niezalogowanych odwiedzających',
    'Proportion of human guest requests versus automated crawlers and bots' =>
        'Stosunek wizyt realnych odwiedzających do automatycznych robotów i crawlerów',
    'Real-time list of currently open user sessions in this tier' =>
        'Lista aktualnie otwartych sesji użytkowników w tej warstwie w czasie rzeczywistym',
    '3 / 12 (Quarter - KPI)' => '3 / 12 (Jedna czwarta - KPI)',
    '4 / 12 (One third - Standard)' => '4 / 12 (Jedna trzecia - Standardowy)',
    '8 / 12 (Two thirds)' => '8 / 12 (Dwie trzecie)',
    '3 rows (Compact KPI)' => '3 wiersze (Kompaktowe KPI)',
    '4 rows (Standard)' => '4 wiersze (Standardowy)',
    '8 rows (Tall)' => '8 wierszy (Wysoki)',
    'Mailbox options' => 'Opcje skrzynki',
    'Folder options' => 'Opcje folderu',
    'Mail actions' => 'Akcje poczty',
    'System Releases' => 'Wersje systemu',
    'Manual Hotfixes' => 'Ręczne poprawki (Hotfixy)',
    'Active manual hotfixes' => 'Aktywne ręczne poprawki',
    'active hotfix(es)' => 'aktywne poprawki',
    'Hotfix Rules & Guarantees' => 'Zasady i gwarancje poprawek',
    'Version stays unchanged' => 'Wersja pozostaje bez zmian',
    'Applying a hotfix never increments your system version' =>
        'Wgranie poprawki nigdy nie podnosi numeru wersji systemu',
    'Zero implicit deletions' => 'Zakaz niejawnego kasowania',
    'Only files explicitly listed in the signed manifest are modified.' =>
        'Modyfikowane są wyłącznie pliki wprost wskazane w podpisanym manifeście.',
    'Per-tier control' => 'Kontrola na każdej warstwie',
    'Switch the tier selector above to load a hotfix onto each tier.' =>
        'Przełącz warstwę pod menu bocznym, aby wczytać poprawkę na wybraną warstwę.',
    'Clean next release upgrade' => 'Bezkonfliktowa kolejna aktualizacja',
    'Future full releases overwrite patched files without version conflicts.' =>
        'Kolejne pełne wydania nadpiszą poprawione pliki bez konfliktu wersji.',
    'Install Manual Hotfix (ZIP or Link)' => 'Wgraj ręczną poprawkę (ZIP lub Link)',
    'Hotfix package source' => 'Źródło paczki poprawki',
    'Upload ZIP File' => 'Wgraj plik ZIP',
    'Fetch from HTTPS Link' => 'Pobierz z linku HTTPS',
    'Select Signed Hotfix Archive (.zip)' => 'Wybierz podpisane archiwum poprawki (.zip)',
    'Ed25519-signed versionless hotfix package (max 25 MB).' =>
        'Podpisana kluczem Ed25519 paczka poprawki bez wersji (maks. 25 MB).',
    'Verify & Inspect Hotfix' => 'Zweryfikuj i sprawdź poprawkę',
    'Direct HTTPS Link to Hotfix (.zip)' => 'Bezpośredni link HTTPS do poprawki (.zip)',
    'Expected SHA-256 Checksum (optional)' => 'Oczekiwana suma kontrolna SHA-256 (opcjonalnie)',
    'Download & Inspect Link' => 'Pobierz i sprawdź link',
    'Hotfix Signature Verified' => 'Podpis poprawki zweryfikowany',
    'Read-only container filesystem detected' => 'Wykryto zablokowany do odczytu system plików kontenera',
    'Run this single host command to apply the verified hotfix safely:' =>
        'Uruchom poniższą komendę na hoście, aby bezpiecznie nałożyć poprawkę:',
    'Docker host command' => 'Komenda hosta Docker',
    'Copy command' => 'Kopiuj komendę',
    'I confirm applying this hotfix (automatic file backup will be created).' =>
        'Potwierdzam wgranie poprawki (zostanie utworzona automatyczna kopia zapasowa plików).',
    'Apply Hotfix Now' => 'Zastosuj poprawkę teraz',
    'Manual Hotfixes Registry' => 'Historia wgranych poprawek (Hotfixów)',
    'Reload hotfixes' => 'Odśwież poprawki',
    'Patch ID' => 'ID poprawki',
    'Base Version' => 'Wersja bazowa',
    'HTTPS Link' => 'Link HTTPS',
    'CLI Hotfix' => 'Poprawka CLI',
    'Included in' => 'Włączona w',
    'Roll back hotfix' => 'Cofnij poprawkę',
    'No manual hotfixes have been installed on this tier.' => 'Brak wgranych ręcznych poprawek dla tej warstwy.',
    'Modified Files' => 'Zmodyfikowane pliki',
    'Hotfix verified. Container filesystem is read-only — copy the host CLI command below.' =>
        'Poprawka zweryfikowana. Kontener ma system plików tylko do odczytu — skopiuj komendę poniżej.',
    'Hotfix verified. Confirm backup to apply without changing version.' =>
        'Poprawka zweryfikowana. Potwierdź kopię zapasową, aby wgrać bez zmiany wersji.',
    'Please select a .zip hotfix archive first.' => 'Najpierw wybierz plik archiwum .zip z poprawką.',
    'Hotfix verification failed.' => 'Weryfikacja poprawki nie powiodła się.',
    'Network error while inspecting hotfix archive.' => 'Błąd sieci podczas sprawdzania archiwum poprawki.',
    'Please enter a valid https:// hotfix link.' => 'Podaj prawidłowy link https:// do poprawki.',
    'Remote hotfix verification failed.' => 'Weryfikacja zdalnej poprawki nie powiodła się.',
    'Network error while downloading remote hotfix.' => 'Błąd sieci podczas pobierania poprawki z linku.',
    'Hotfix installation failed.' => 'Instalacja poprawki nie powiodła się.',
    'Hotfix applied successfully. System version unchanged.' =>
        'Poprawka została wgrana pomyślnie. Wersja systemu pozostała bez zmian.',
    'Unexpected error while applying hotfix.' => 'Nieoczekiwany błąd podczas wgrywania poprawki.',
    'Staged hotfix package discarded.' => 'Odrzucono przygotowaną paczkę poprawki.',
    'Hotfix rollback failed.' => 'Cofnięcie poprawki nie powiodło się.',
    'Unexpected error during hotfix rollback.' => 'Nieoczekiwany błąd podczas cofania poprawki.',
    'Docker host command copied to clipboard.' => 'Skopiowano komendę hosta Docker do schowka.',
    'Verify File Integrity' => 'Sprawdź spójność plików',
    'Runtime Warning' => 'Ostrzeżenie w ruchu',
    'File integrity verified: all tracked files match SHA-256 baseline.' =>
        'Spójność plików zweryfikowana: wszystkie śledzone pliki są zgodne z sumami SHA-256.',
    'No installed release manifest baseline found yet for this tier.' =>
        'Brak zapisanego manifestu bazowego wydania dla tej warstwy.',
    'File integrity drift detected on disk' => 'Wykryto niezgodność plików na dysku',
    'File integrity verification failed.' => 'Weryfikacja spójności plików nie powiodła się.',
    'Install System Release (ZIP or Link)' => 'Zainstaluj wydanie systemu (ZIP lub Link)',
    'Release package source' => 'Źródło paczki wydania',
    'Direct HTTPS Link to Release (.zip)' => 'Bezpośredni link HTTPS do wydania (.zip)',
    'Please enter a valid https:// release link.' => 'Podaj prawidłowy link https:// do wydania.',
    'Remote release verification failed.' => 'Weryfikacja zdalnego wydania nie powiodła się.',
    'Network error while downloading remote release.' => 'Błąd sieci podczas pobierania zdalnego wydania.',
    'Upload Package Manually' => 'Wgraj ręcznie paczkę',
    'Last Installed' => 'Ostatnia instalacja',
    'Tier switched via sidebar menu' => 'Zmiana warstwy pod menu bocznym',
    'Update Readiness Diagnostics' => 'Diagnostyka gotowości aktualizacji',
    'All Checks OK' => 'Wszystko w normie',
    'Attention' => 'Wymaga uwagi',
    'Action Required' => 'Wymagana reakcja',
    'diag_tuf_keyring_title' => 'Klucze Ed25519 i TUF Keyring',
    'diag_tuf_ok' => 'Zaufane klucze podpisu wydań i poprawek są aktywne.',
    'diag_tuf_warn' => 'Wymuszanie podpisu wyłączone (tryb deweloperski).',
    'diag_tuf_fail' => 'Brak aktywnego klucza Ed25519 w config/updater/keyring.json lub brak rozszerzenia crypto.',
    'diag_db_ddl_title' => 'Silnik bazy i deklaratywne DDL',
    'diag_db_ddl_ok' => 'Wersja bazy oraz tabele wersji i poprawek warstwy są gotowe do synchronizacji.',
    'diag_db_ddl_warn' => 'Brak połączenia z bazą lub tabela rejestru poprawek oczekuje na synchronizację.',
    'diag_db_ddl_fail' => 'Niewspierana wersja silnika bazy (wymagane MariaDB >= 10.6 lub MySQL >= 8.0).',
    'diag_update_lock_title' => 'Blokada maintenance i kolejka fazowa',
    'diag_update_lock_ok' => 'Brak aktywnej blokady maintenance ani oczekującej fazy B schematu.',
    'diag_update_lock_warn' => 'Dwufazowa aktualizacja oczekuje na finalizację schematu (Faza B).',
    'diag_update_lock_fail' => 'Blokada maintenance jest aktywna — trwa inna operacja aktualizacji.',
    'diag_integrity_title' => 'Manifest bazowy i aktywne poprawki',
    'diag_integrity_manifest_ok' => 'Manifest bazowy SHA-256 zainstalowanego wydania jest dostępny na dysku.',
    'diag_integrity_seed_ok' => 'Zweryfikowano bazową instalację początkową; manifest powstanie przy kolejnym wydaniu.',
    'diag_disk_space_title' => 'Miejsce na kopię zapasową i staging',
    'diag_disk_ok' => 'Wystarczająca ilość wolnego miejsca na archiwum rollbacku i rozpakowanie paczki.',
    'diag_disk_warn' => 'Poniżej 256 MiB bufora bezpieczeństwa dla kopii zapasowej dużych wydań.',
    'diag_disk_fail' => 'Za mało wolnego miejsca (< 50 MiB) lub katalog storage/backups bez prawa zapisu.',
    'diag_fs_transport_title' => 'Zapis drzewa kodu i transport paczek',
    'diag_fs_ok' => 'Aktualizacja Web w miejscu aktywna (automatyczny podział paczek na części po 4 MB).',
    'diag_fs_ro_container' => 'Kontener z kodem tylko do odczytu — nakładaj paczki komendą CLI na hoście.',
    'diag_fs_fail' => 'Wymagane PHP >= 8.4 oraz prawo zapisu do katalogów storage/{updates,backups,cache}.',
];
