# ShutterControl

IP-Symcon-Modul (`IPSModuleStrict`) zur Steuerung von Rollläden und Jalousien mit einer interaktiven SVG-Visualisierungskachel für die Tile-Visu. Unterstützt werden **Homematic IP (HmIP-BROLL-2)** sowie **Zigbee / Zigbee2MQTT (Iluminize 5128-10)** inklusive optionaler Laufzeit-Positionsberechnung, externer Taster, Wochenplan und Sonnenstandsautomatik.

## Inhaltsverzeichnis

1. [Funktionsumfang](#funktionsumfang)
2. [Voraussetzungen](#voraussetzungen)
3. [Software-Installation](#software-installation)
4. [Einrichten der Instanzen in IP-Symcon](#einrichten-der-instanzen-in-ip-symcon)
5. [Eigenschaften & Attribute](#eigenschaften--attribute)
6. [Variablen & Aktionen](#variablen--aktionen)
7. [Visualisierung & Laufzeitverhalten](#visualisierung--laufzeitverhalten)
8. [Fehlersuche & Debug](#fehlersuche--debug)

## Funktionsumfang

* **Aktoranbindung & Synchronisation:**
  * Homematic IP (`hmip_broll_2`) über `HM_WriteValueFloat(..., 'LEVEL', ...)` und `HM_WriteValueBoolean(..., 'STOP', true)` sowie Rücksync über `LEVEL`.
  * Zigbee2MQTT (`iluminize_5128_10`) über `Z2M_WriteValueInteger(...)` mit optionaler Laufzeit-Positionsberechnung (`Z2MUseCalculatedPosition`), Endlagen-Umsetzung (`0` / `100`), automatischem Stopp bei Zwischenzielen und Stopp-Echo-Filterung.
  * Positionsinvertierung (`InvertPosition`) für Aktor- und Visualisierungsebene.
* **Externe Taster:**
  * Auswertung über `MessageSink()` (`VM_UPDATE`) mit Mikrosekunden-Entprellung (`microtime(true)`) und optionalem Stopp bei wiederholter Betätigung während der Fahrt (`ButtonStopOnRepeat`).
* **Exklusive Automatik:**
  * **Wochenplan:** Automatisch erzeugtes Ereignis (`AutoSchedule`, Typ 2) mit den Aktionen *Zu* und *Auf*, gecachtem Payload (`CachedScheduleJson`) und Overlay-Ansicht in der Kachel.
  * **Sonnenstand:** Zyklischer `SunTimer` (60 s) auf Basis von Sonnenauf- und Sonnenuntergangsvariablen, Minuten-Offsets und tagesbezogener Auslösesperre.
* **Performance-Optimierungen:**
  * One-Shot-`MotionTimer` im Backend ohne zyklisches Polling während der Fahrt.
  * Einzelne `requestAnimationFrame`-Schleife in `module.html`, Verzicht auf `feDropShadow` auf dem Behang-Container, DOM-Cache für den Wochenplan und Positionsabgleich bei `visibilitychange`.

## Voraussetzungen

* IP-Symcon ab Version 9.1 (SDK mit `IPSModuleStrict` und `GetVisualizationTile()` / `UpdateVisualizationValue()`).
* Je nach gewähltem Aktortyp eine aktive Homematic-IP-Instanz oder eine Zigbee2MQTT-Instanz.

## Software-Installation

1. Die Dateien `module.php` und `module.html` (zuvor ggf. aus `module_2.php` / `module_2.html` umbenannt) zusammen mit `module.json` und `library.json` im Modulverzeichnis ablegen.
2. In der IP-Symcon-Verwaltungskonsole unter **Module** das Modul neu laden.
3. Sicherstellen, dass `prefix` (`SHC_*`) in `module.json` zu den registrierten Timern (`SHC_CheckSunSchedule`, `SHC_UpdateMotion`) passt.

## Einrichten der Instanzen in IP-Symcon

1. Neue Instanz **ShutterControl** im Objektbaum anlegen.
2. Den gewünschten **Aktortyp** (`hmip_broll_2` oder `iluminize_5128_10`) sowie die zugehörigen Instanz- und Variablen-IDs hinterlegen.
3. Bei Zigbee-Aktoren mit berechneter Position `Z2MRuntimeUpSec`, `Z2MRuntimeDownSec` und `Z2MStopPosition` prüfen.
4. Optional externe Taster-Variablen (`ButtonUpVarID`, `ButtonDownVarID`) sowie Automatik-Modus (`schedule` / `sun`) konfigurieren.
5. Den Dialog mit **Übernehmen** speichern, damit Attribute (`LastButtonHandledAtMicro`, `CachedScheduleJson`) und `MessageSink`-Registrierungen aktualisiert werden.

## Eigenschaften & Attribute

### Wichtige Eigenschaften

| Eigenschaft | Typ | Standard | Beschreibung |
| :--- | :--- | :--- | :--- |
| `ActorType` | string | `hmip_broll_2` | Aktortyp (`hmip_broll_2` oder `iluminize_5128_10`). |
| `HmInstanceID` | integer | `0` | Instanz-ID des Homematic-IP-Aktors. |
| `HmLevelVariableID` | integer | `0` | Optionale `LEVEL`-Variable für den Rücksync. |
| `Z2MInstanceID` | integer | `0` | Instanz-ID des Zigbee2MQTT-Aktors. |
| `Z2MPositionVariableID` | integer | `0` | Optionale Positionsvariable für Property-Ident und Sync. |
| `Z2MStopPosition` | integer | `50` | Wert, der bei Zigbee als Stopp gesendet wird. |
| `Z2MRuntimeUpSec` | integer | `35` | Laufzeit für Aufwärtsfahrt in Sekunden. |
| `Z2MRuntimeDownSec` | integer | `35` | Laufzeit für Abwärtsfahrt in Sekunden. |
| `Z2MUseCalculatedPosition` | boolean | `true` | Berechnete Position und Endlagen-/Stopp-Logik für Zigbee. |
| `ButtonUpVarID` / `ButtonDownVarID` | integer | `0` | Variablen-IDs externer Taster. |
| `ButtonUpValue` / `ButtonDownValue` | string | `1_single` / `2_single` | Erwartete Auslösewerte der Taster. |
| `ButtonStopOnRepeat` | boolean | `true` | Stoppt eine laufende Fahrt bei erneuter Tasterbetätigung. |
| `DefaultStep` | integer | `25` | Schrittweite (1–50 %) beim Tippen auf die SVG-Szene. |
| `InvertPosition` | boolean | `false` | Invertiert Positionswerte zwischen Modul und Aktor. |
| `EnableMessageSink` | boolean | `true` | Aktiviert die Überwachung der Aktor-Synchronisationsvariable. |
| `AutoEnabled` | boolean | `false` | Grundzustand der Automatik. |
| `AutoMode` | string | `schedule` | Aktiver Automatik-Modus (`schedule` oder `sun`). |
| `SunMode` | string | `off` | Sonnensteuerung (`off`, `up`, `down`, `both`). |
| `SunriseVariableID` / `SunsetVariableID` | integer | `0` | Variablen-IDs für Sonnenauf- und Sonnenuntergang. |
| `SunriseOffsetMinutes` / `SunsetOffsetMinutes` | integer | `0` | Minuten-Offsets für die Sonnensteuerung. |

### Relevante Attribute

* `LastButtonHandledAtMicro`: Zeitstempel (`microtime(true)`) für die Taster-Entprellung.
* `CachedScheduleJson`: Zwischenspeicher für den Wochenplan-Payload (`scheduleGroups`).
* `IgnoreNextStopEcho`: Unterdrückt das Echo nach einem eigenen Zigbee-Stopp.

## Variablen & Aktionen

* **Position** (`~Shutter`, Integer, Aktion aktiviert): Soll-/Ist-Position in Prozent (`0–100`).
* **AutoMode** (Integer, Profil `SHC.AutoMode.<InstanceID>`, Aktion aktiviert): `0` = Wochenplan, `1` = Sonnenstand.
* **RequestAction-Identifier**: `Position`, `Stop`, `Command` (`up`, `down`, `stop`), `AutoEnabled`, `AutoMode`, `Sync`.

## Visualisierung & Laufzeitverhalten

* **Zigbee (`iluminize_5128_10`)**: `BuildVisualizationPayload()` überträgt `runtimeSec` aus `Z2MRuntimeDownSec` bzw. `Z2MRuntimeUpSec`.
* **Homematic IP (`hmip_broll_2`)**: `BuildVisualizationPayload()` überträgt aktuell `null` für `runtimeSec`. In `module.html` greift deshalb der Fallback `motionState.runtimeSec || 35` (Initialwert `35` s). Für eine gerätespezifische Homematic-Laufzeit muss diese im Modul ergänzt werden.

## Fehlersuche & Debug

* **Debug-Fenster der Instanz** öffnen und `ApplyChanges`, `RequestAction`, `Motion`, `Button`, `Z2M` / `HmIP` sowie `Visu` beobachten.
* Nach Änderungen an `module.html` in der Tile-Visu einen Hard-Reload (`Strg + F5`) durchführen.
* Bei fehlenden Attributen nach einem Modul-Update die Instanz einmal mit **Übernehmen** neu speichern.