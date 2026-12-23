# LMSIptvErrorsPlugin

![Licencja: GPL-2.0-only](https://img.shields.io/badge/licencja-GPL--2.0--only-blue)
![PHP ≥ 8.1](https://img.shields.io/badge/PHP-%E2%89%A5%208.1-777bb4)
![LMS-PLUS](https://img.shields.io/badge/LMS--PLUS-wtyczka-2e7d32)

Wtyczka LMS-PLUS dla NOC/ISP. Pokazuje błędy IPTV z monitoringu SGT i łączy je z klientami, lokalizacjami i portami przełączników.

- **Podsumowanie dla NOC:** jeden ekran ze statusem i listą pozycji do sprawdzenia.
- **Szczegóły:** podsieci, dekodery, grupy multicast, modele, awarie i klienci.
- **Trendy:** wykres 24 h, zmiana względem ostatniej godziny i względem wczoraj.
- **Lokalizacja:** mapa z danych LMS. Opcjonalnie mapa, flapy i błędy portów z LibreNMS.
- **Karta klienta:** ramka „Błędy IPTV klienta” w LMS.

![Podsumowanie dla NOC](docs/screenshot.png)

<details>
<summary>Zrzut ekranu: widok „Dekodery”</summary>

![Widok Dekodery](docs/screenshot-devices.png)

</details>

<sub>Zrzuty pokazują fikcyjne dane, bez menu LMS.</sub>

## Spis treści

- [Wymagania](#wymagania)
- [Instalacja](#instalacja)
- [Ochrona danych w storage](#ochrona-danych-w-storage)
- [Konfiguracja](#konfiguracja)
- [Timer historii](#timer-historii)
- [Widoki](#widoki)
- [Status i progi alarmów](#status-i-progi-alarmów)
- [Integracja z LibreNMS](#integracja-z-librenms)
- [Źródła danych](#źródła-danych)
- [Pliki robocze](#pliki-robocze)
- [Ograniczenia](#ograniczenia)
- [Rozwiązywanie problemów](#rozwiązywanie-problemów)
- [Licencja](#licencja)

## Wymagania

| Element | Wymagany | Uwagi |
|---|---|---|
| LMS-PLUS, PHP ≥ 8.1 z `curl` i `mbstring` | tak | |
| Klucz API SGT | tak | [portal SGT](https://portal.sgt.net.pl/), „Dane do monitoringu w zewnętrznych systemach” |
| Katalog `storage/` w LMS z prawem zapisu dla użytkownika WWW | tak | np. `apache` |
| systemd | zalecany | timer historii |
| `LMSJamboxPlugin` | opcjonalny | łączy dekodery z klientami przez SMS SGT. Bez niego wtyczka szuka klienta po MAC i IP z LMS. |
| LibreNMS z API v0 | opcjonalny | lokalizacja dekoderów, flapy i błędy portów |

## Instalacja

Ścieżki w przykładach zakładają LMS w `/var/www/html/lmsplus` i użytkownika `apache`.

1. Pobierz wtyczkę do katalogu `plugins/`:

   ```bash
   cd /var/www/html/lmsplus/plugins
   git clone https://github.com/kyob/LMSIptvErrorsPlugin.git
   chown -R apache:apache LMSIptvErrorsPlugin
   ```

2. Jeśli działa SELinux, przywróć konteksty: `/usr/sbin/restorecon -Rv LMSIptvErrorsPlugin`.
3. Zablokuj dostęp HTTP do plików roboczych: [Ochrona danych w storage](#ochrona-danych-w-storage).
4. Włącz „LMS IPTV Errors plugin” w **Konfiguracja → Wtyczki**. Jeśli nie ma go na liście, uruchom w katalogu LMS `sudo -u apache composer update --no-dev`.
5. Zaimportuj `configexport-iptv-errors-wartoscglobalna.ini` w **Konfiguracja → Interfejs → Import**.
6. Dodaj `api_key` w sekcji `iptv-errors` w **Konfiguracja → Interfejs**. Plik ini go nie zawiera.
7. Nadaj użytkownikom uprawnienie „Błędy IPTV” (`iptverrors_full_access`).
8. Włącz [timer historii](#timer-historii).

Strona jest w menu **TV → Błędy IPTV** (`?m=iptverrors`). Bez `LMSJamboxPlugin` wpis jest w menu **Sieci IP**.

Wtyczka nie zmienia schematu bazy.

## Ochrona danych w storage

> [!WARNING]
> Zablokuj dostęp HTTP do `storage/iptv-errors/`. Pliki zawierają adresy MAC i IP, numery seryjne oraz dane klientów. Prawa `0600` ich nie chronią, bo serwer WWW działa jako właściciel plików.

Przykład dla Apache, w konfiguracji vhosta:

```apache
<Directory "/var/www/html/lmsplus/storage/iptv-errors">
    Require all denied
</Directory>
```

Sprawdź konfigurację, przeładuj serwer i wykonaj test po pierwszym pobraniu danych:

```bash
/usr/sbin/apachectl configtest && systemctl reload httpd
curl -s -o /dev/null -w '%{http_code}\n' https://ADRES-LMS/storage/iptv-errors/cache.json   # 403
```

## Konfiguracja

Ustawienia są w bazie: **Konfiguracja → Interfejs**, sekcja `iptv-errors`. Nie wpisuj kluczy do plików w katalogu wtyczki, bo leży on w katalogu serwera WWW.

| Zmienna | Opis | Domyślnie |
|---|---|---|
| `api_key` | klucz API SGT, wysyłany w nagłówku `X-API-Key` | brak, **wymagany** |
| `url` | adres metryk | `https://device-errors-api.sgt.net.pl/api/metrics` |
| `errors_url` | adres zdarzeń per dekoder | `url` z końcówką `/errors` zamiast `/metrics` |
| `cache_ttl` | cache metryk, zdarzeń i widoków szczegółów, w sekundach | `30` |
| `history_interval` | minimalny odstęp migawek zapisywanych przez stronę, w sekundach | `300` |
| `stb_cache_ttl` | cache listy dekoderów z SMS SGT, w sekundach | `600` |
| `librenms_enabled` | `1` włącza LibreNMS, `0` wyłącza. Nie wpisuj `false`: wtyczka odczyta to jako włączone. | wyłączone |
| `librenms_url` | adres API, np. `https://librenms.example.com/api/v0` | **zawsze ustaw własny** |
| `librenms_api_token` | token API, wysyłany w nagłówku `X-Auth-Token` | brak |
| `librenms_cache_ttl` | cache odpowiedzi LibreNMS, w sekundach | `600` |
| `alert_threshold_*` | [progi alarmów](#progi-w-konfiguracji) | patrz tabela progów |

Nie ustawiaj `history_interval` poniżej `300`. Historia ma limit 288 migawek, więc krótszy odstęp skraca ją poniżej 24 h.

## Timer historii

Timer zapisuje migawkę co 5 minut. Bez niego migawki powstają tylko wtedy, gdy ktoś otworzy stronę.

1. Utwórz katalog roboczy:

   ```bash
   install -d -o apache -g apache -m 750 /var/www/html/lmsplus/storage/iptv-errors
   /usr/sbin/restorecon -Rv /var/www/html/lmsplus/storage/iptv-errors   # tylko z SELinux
   ```

2. Skopiuj jednostki:

   ```bash
   cd /var/www/html/lmsplus/plugins/LMSIptvErrorsPlugin
   cp bin/lms-plugin-iptv-errors-collect.{service,timer} /etc/systemd/system/
   ```

3. W skopiowanym pliku `.service` popraw `ReadWritePaths`. Wartość musi wskazywać istniejący katalog `storage` w LMS:

   ```ini
   ReadWritePaths=/var/www/html/lmsplus/storage/iptv-errors
   ```

   Jeśli masz inne ścieżki lub użytkownika, zmień też `User`, `WorkingDirectory` i `ExecStart`.

4. Uruchom kolektor raz i włącz timer:

   ```bash
   systemctl daemon-reload
   systemctl start lms-plugin-iptv-errors-collect.service
   systemctl show lms-plugin-iptv-errors-collect.service -p Result   # Result=success
   systemctl enable --now lms-plugin-iptv-errors-collect.timer
   ```

Test ręczny, z katalogu wtyczki: `sudo -u apache php bin/lms-iptv-errors-collect.php -C /etc/lms/lms.ini`.

## Widoki

| Zakładka | `view` | Zawartość | CSV |
|---|---|---|:---:|
| Podsumowanie | — | status, kafelki, „Wymaga reakcji” | |
| Podsieci | `subnets` | błędy, udział, health, awarie, zmiany, wykres 24 h | ✓ |
| Dekodery | `devices` | dekodery z ostatnich zdarzeń: MAC, IP, model, serial, lokalizacja, błędy, grupy, wykres 24 h, klient | ✓ |
| Grupy multicast | `streams` | 15 największych grup, przycisk pokazuje wszystkie | ✓ |
| Modele | `models` | błędy, udział, stawka błędów na zarejestrowany dekoder, awarie | ✓ |
| Awarie | `emg` | kandydaci na dekoder w stanie awaryjnym | ✓ |
| Klienci | `customers` | klienci z co najmniej 2 dekoderami na liście zdarzeń lub sumą co najmniej 20 błędów | |
| Flapy portów | `flaps` | zmiany stanu portów z 24 h i liczba dekoderów z błędami na przełączniku ¹ | |
| Porty | `ports` | porty z błędami, flapami lub bez linku ¹ | |
| Mapa LMS | `loc_lms` | dekodery według współrzędnych węzłów klienta w LMS | |
| Mapa LibreNMS | `loc_lnms` | dekodery według lokalizacji przełącznika, z danymi portu ¹ | |

¹ Wymaga [LibreNMS](#integracja-z-librenms).

**Narzędzia w widokach szczegółów:**

- Filtr tekstowy zapisuje się w adresie (`&q=`). Klawisz `/` ustawia w nim kursor.
- „Tylko z błędami” jest domyślnie włączone. W widoku „Awarie” wyłącz je, aby zobaczyć wszystkich kandydatów.
- Kliknięcie nagłówka sortuje tabelę. Kliknięcie adresu MAC kopiuje go.
- Mapy mają widok punktów i heatmapę. `&group=switch|subnet|location` grupuje dekodery.

**Oznaczenia:**

- **Δ** to zmiana względem migawki sprzed ok. 1 h.
- **vs wczoraj** to zmiana względem migawki sprzed 23–25 h.
- **Health** (0–100, 100 = najgorzej) składa się z trzech części: błędy względem najgorszej podsieci (50%), awaria (30%), wzrost Δ (20%).
- **odstająca** oznacza wartość powyżej 1000 błędów. Wtyczka nie dolicza jej do błędów dekodera.

## Status i progi alarmów

| Status | Znaczenie |
|---|---|
| 🟢 zielony | brak pozycji do sprawdzenia |
| 🟡 żółty | co najmniej jedna pozycja do sprawdzenia |
| 🔴 czerwony | duży skok sumy błędów lub podsieć z alarmem w 2 kolejnych odczytach |
| ⚪ szary | brak pozycji, ale historia jest za krótka do oceny progów |

Progi porównują udział podsieci lub grupy w sumie błędów z jej typowym udziałem. Dzięki temu wieczorny wzrost we wszystkich podsieciach nie wywołuje alarmu.

| Alarm | Warunek | Poziom |
|---|---|---|
| Skok sumy | ≥ 2 × mediana z 12 migawek i ≥ 400 błędów | czerwony |
| Skok sumy | ≥ 1,5 × mediana i ≥ 250 błędów | żółty |
| Podsieć | ≥ 10 błędów i ≥ 2 × oczekiwana liczba + 3 | żółty, po 2 odczytach czerwony |
| Grupa multicast | ≥ 40 błędów i ≥ 3 × oczekiwana liczba + 3, 2 odczyty z rzędu | żółty |
| Awaria dekodera | API zgłasza awarię w podsieci | żółty |
| 3 podsieci z najwyższym health | health ≥ 30; działa bez historii | żółty |
| Dekoder z wieloma błędami | ≥ 20 błędów w jednym odczycie | informacja |

Progi z historii działają od 6 h i 36 migawek. Migawki z sumą powyżej 500 nie wchodzą do bazy porównania. Progi dobrano na podstawie jednej doby u jednego operatora, więc sprawdź je na własnych danych.

Najgorsza podsieć z błędami zawsze ma health co najmniej 50. Dlatego status jest żółty, gdy błędy ma choć jedna podsieć.

### Progi w konfiguracji

Pozostałe progi z tabeli są stałe w kodzie.

| Zmienna | Znaczenie | Domyślnie |
|---|---|---|
| `alert_threshold_min_baseline_hours` | minimalna długość historii, h | `6` |
| `alert_threshold_max_usable_total` | największa suma błędów w bazie porównania | `500` |
| `alert_threshold_spike_window` | liczba migawek do mediany skoku | `12` |
| `alert_threshold_spike_bad_min` | minimalna suma dla czerwonego skoku | `400` |
| `alert_threshold_spike_warn_min` | minimalna suma dla żółtego skoku | `250` |
| `alert_threshold_prev_min_age` | minimalny wiek poprzedniego odczytu, s | `150` |

## Integracja z LibreNMS

Ustaw `librenms_enabled=1`, `librenms_url` i `librenms_api_token`. Wtyczka tylko odczytuje dane. Bez tych ustawień nie wysyła żadnych zapytań do LibreNMS.

Wtyczka szuka adresu MAC dekodera w tablicy FDB i ustala przełącznik, port oraz lokalizację. Mapa pokazuje punkty, gdy lokalizacje w LibreNMS mają współrzędne GPS.

Widok „Porty” pokazuje port, gdy spełnia on co najmniej jeden warunek:

- ma niezerowy licznik `ifInErrors` lub `ifOutErrors`,
- miał zmianę stanu w ostatnich 7 dniach,
- jest włączony administracyjnie, ale nie ma linku.

Plakietka **FDB×>1** oznacza MAC widoczny na więcej niż jednym porcie. Dopasowanie portu z sysloga (`1:22`) do nazwy interfejsu (`eth1/0/22`) używa numerów portu i może być niedokładne.

<details>
<summary>Używane endpointy API v0</summary>

| Endpoint | Dane |
|---|---|
| `GET /ports/mac/{mac}` | port z FDB |
| `GET /devices/{id}` | przełącznik i lokalizacja |
| `GET /resources/locations` | współrzędne GPS |
| `GET /resources/fdb/{mac}/detail` | wszystkie porty z danym MAC |
| `GET /devices/{hostname}/ports?columns=…` | liczniki i stan portów |
| `GET /logs/eventlog`, `GET /logs/eventlog/{hostname}` | zmiany stanu portów |
| `GET /logs/syslog?device_id={id}` | ostatni link up/down |
| `GET /ports/{id}` | nazwa portu dla zdarzenia |

</details>

### Test z linii poleceń

```bash
# z katalogu LMS; dekodery z ostatnich zdarzeń
sudo -u apache php plugins/LMSIptvErrorsPlugin/bin/lms-iptv-errors-test-librenms.php -C /etc/lms/lms.ini
# jeden adres MAC
sudo -u apache php plugins/LMSIptvErrorsPlugin/bin/lms-iptv-errors-test-librenms.php -C /etc/lms/lms.ini --mac=02:00:5e:10:00:01
# test na danych wbudowanych, bez LMS i sieci
php plugins/LMSIptvErrorsPlugin/bin/lms-iptv-errors-test-librenms.php --mock
```

| Kod wyjścia | Znaczenie |
|:---:|---|
| `0` | znaleziono lokalizację co najmniej jednego dekodera; z `--mock`: test poprawny |
| `1` | błąd konfiguracji lub LibreNMS wyłączone; z `--mock`: test niepoprawny |
| `2` | nie znaleziono żadnej lokalizacji |
| `3` | test danych portów nie przeszedł |

## Źródła danych

```mermaid
flowchart LR
    M["API SGT<br/>metryki"] --> P["LMSIptvErrorsPlugin"]
    E["API SGT<br/>zdarzenia"] --> P
    S["SMS SGT<br/>przez LMSJamboxPlugin"] -.-> P
    L["LibreNMS<br/>API v0"] -.-> P
    B[("Baza LMS")] --> P
    P <--> C[("storage/iptv-errors<br/>cache i historia")]
    P --> W["Strona Błędy IPTV"]
    P --> K["Karta klienta"]
```

<sub>Linia przerywana oznacza źródło opcjonalne.</sub>

| Źródło | Dane |
|---|---|
| API SGT, `url` | metryki OpenMetrics: `device_errors`, `device_emergency`, `subnet_errors`, `subnet_emergency`, `stream_errors` |
| API SGT, `errors_url` | ok. 200 ostatnich zdarzeń: MAC, IP, model, grupa, błędy, czas. SGT nie dokumentuje tego adresu. |
| SMS SGT | rejestr dekoderów: MAC → numer klienta → `customers.tv_cust_number` w LMS |
| Baza LMS | klienci, węzły, adresy, przełączniki |
| LibreNMS | patrz [Integracja z LibreNMS](#integracja-z-librenms) |

**Lokalizacja dekodera** pochodzi z pierwszego źródła, które ma dane: LibreNMS, węzeł LMS z tym adresem MAC, adres klienta.

**Mapy** pobierają w przeglądarce Leaflet z `unpkg.com` oraz kafelki z OpenStreetMap, Wikimedia lub CARTO. Jeśli używasz nagłówka CSP, dopuść te domeny.

## Pliki robocze

Wtyczka zapisuje pliki w `storage/iptv-errors/` w katalogu LMS, z prawami `0600`.

| Plik | Zawartość |
|---|---|
| `cache.json` | ostatnie metryki |
| `events.json` | ostatnie zdarzenia per dekoder |
| `stb.json` | dekodery z SMS SGT |
| `history.json` | migawki z 24 h |
| `heavy-cache.json` | gotowe dane widoków szczegółów |
| `librenms.json` | lokalizacje per MAC |
| `librenms-locations.json` | współrzędne lokalizacji |
| `librenms-events.json` | zdarzenia portów, widok „Flapy portów” |
| `librenms-portstats.json` | liczniki portów |
| `librenms-flaps.json` | zdarzenia per przełącznik |
| `librenms-syslog.json` | link up/down z sysloga |
| `librenms-fdb.json` | porty per MAC |
| `fail-*.json` | ostatni błąd źródła; wstrzymuje kolejne zapytania na 90 s |
| `*.lock` | blokady zapisu |

## Ograniczenia

- Lista dekoderów obejmuje ok. 200 ostatnich zdarzeń, nie wszystkie dekodery z błędami.
- API SGT nie podaje MAC dekodera w awarii. Widok „Awarie” pokazuje dekodery tego samego modelu z tej samej podsieci.
- Podsumowanie używa liczby dekoderów i klientów z ostatniego otwarcia widoku szczegółów. Te liczby mogą być nieaktualne.
- Δ działa po 30 min historii, „vs wczoraj” po 23 h.
- „Odśwież” pobiera metryki najwyżej co 15 s, a dane z SMS SGT i LibreNMS co 60 s.
- Dopasowanie IP do podsieci działa tylko dla IPv4.

## Rozwiązywanie problemów

| Objaw | Co zrobić |
|---|---|
| „Brak klucza API” | Ustaw `api_key` w sekcji `iptv-errors`. |
| „API zwróciło HTTP 401” | Sprawdź klucz w portalu SGT i wpisz aktualny. |
| „Nie można zapisać” lub „Nie można utworzyć katalogu” | Sprawdź właściciela katalogu i [SELinux](#selinux). |
| Kolektor kończy się kodem `226/NAMESPACE` | Popraw `ReadWritePaths`: [Timer historii](#timer-historii), krok 3. |
| „Ostatnia migawka historii jest sprzed … min” | Sprawdź `systemctl status lms-plugin-iptv-errors-collect.timer` i `journalctl -u lms-plugin-iptv-errors-collect.service`. |
| Szary status | Poczekaj 6 h na historię i sprawdź timer. |
| Brak pozycji w menu | Sprawdź uprawnienie „Błędy IPTV” i włączenie wtyczki. |
| Dekodery bez klientów | Sprawdź `LMSJamboxPlugin` i numer klienta TV w LMS. |
| Stary wygląd lub błąd szablonu po aktualizacji | Usuń z `templates_c/` w LMS pliki `*iptverrors*.php`. |
| HTTP 500 | Sprawdź log PHP, np. `/var/log/php-fpm/www-error.log`. |

### SELinux

Katalog roboczy musi mieć kontekst z prawem zapisu dla serwera WWW. Pliki skopiowane spoza katalogu WWW często go nie mają.

```bash
ls -ldZ /var/www/html/lmsplus/storage/iptv-errors          # oczekiwany typ: httpd_sys_rw_content_t
/usr/sbin/restorecon -Rv /var/www/html/lmsplus/storage/iptv-errors
```

Jeśli typ się nie zmienił, dodaj regułę na stałe:

```bash
/usr/sbin/semanage fcontext -a -t httpd_sys_rw_content_t "/var/www/html/lmsplus/storage/iptv-errors(/.*)?"
/usr/sbin/restorecon -Rv /var/www/html/lmsplus/storage/iptv-errors
```

Odmowy pokazuje `/usr/sbin/ausearch -m avc -ts recent`.

## Licencja

GPL-2.0-only, pełny tekst: [LICENSE](LICENSE). Historia zmian: [CHANGELOG.md](CHANGELOG.md).
