# Changelog

## [Niewydane]

### Dodano
- Widoki: Klienci, Flapy portów, Porty, Mapa LMS i Mapa LibreNMS (kółka, heatmapa, grupowanie).
- Integracja z LibreNMS: lokalizacja dekoderów, błędy i flapy portów, syslog, FDB.
- Wykres 24 h per dekoder, porównanie z wczoraj, health podsieci, filtry „Klient ma >1 STB” i „Cichy zanik”.
- Sortowanie tabel, kopiowanie MAC kliknięciem, link z podsieci, grupy i modelu do dekoderów.
- Test CLI integracji z LibreNMS, z trybem `--mock`.

### Zmieniono
- **`librenms_url` nie ma wartości domyślnej.** Bez niej LibreNMS jest wyłączone.
- Trzy podsieci z najwyższym health to informacja, nie zmieniają statusu.
- `history_interval` ma minimum 300 s.
- Podsumowanie podaje wiek danych szczegółowych, po godzinie pokazuje „—”.
- Widok Awarie nie ma filtra „Tylko z błędami”. W Portach filtr obejmuje błędy i flapy.
- Nowe README ze zrzutami.

### Naprawiono
- „Odśwież” wysyła POST; token CSRF nie trafia do adresu URL.
- `ReadWritePaths` w jednostce systemd wskazuje katalog `storage` LMS.
- LibreNMS: wiek cache per wpis, backoff po awarii, `false` wyłącza integrację, limit odpowiedzi 4 MB.
- Mapa nie znika po auto-odświeżeniu.
- Kolory stanów w CSS, zielony status przy dekoderze w awarii, wartości odstające na wykresie 24 h.
- Sortowanie Δ, procentów i dat.
- Ostrzeżenie `fputcsv` w PHP 8.4.
- Ostrzeżenie Composera „Ambiguous class resolution” dla `ConfigHelper`.

## [1.0.0] - 2026-11-24

### Dodano
- Widok podsumowania dla NOC (status, kafelki, alarmy) i widoki szczegółów: podsieci, dekodery, grupy multicast, modele, awarie (`?m=iptverrors&view=...`).
- Historia metryk (timer systemd, co 5 min) z wykresem 24 h i Δ ~1 h.
- Progi alarmów z historii (skok sumy, podsieci, grupy, awarie) — konfigurowalne w sekcji `iptv-errors`.
- Hook `customerinfo`: box „Błędy IPTV klienta” w karcie klienta.
- Filtr `q` w URL, auto-odświeżanie bez przeładowania, eksport CSV (także widok awarii), kopiowanie MAC, skrót `/`.
- Hardening jednostki systemd; POST + token CSRF dla odświeżania i CSV; zapytania SQL tylko na bindach.

### Zmieniono
- Cache plikowy w `storage/iptv-errors/` z prawami 0600; ciężkie zapytania tylko w widokach devices/emg.

### Naprawiono
- Błąd parsowania szablonu Smarty (usunięty operator `??`).
