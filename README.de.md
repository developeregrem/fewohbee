# FewohBee — Open-Source-Software für Pension, Gästehaus und Ferienwohnung

[![Lizenz: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg)](LICENSE)
[![Neueste Version](https://img.shields.io/github/v/release/developeregrem/fewohbee)](https://github.com/developeregrem/fewohbee/releases)
[![Übersetzungsstand](https://hosted.weblate.org/widget/fewohbee/svg-badge.svg)](https://hosted.weblate.org/engage/fewohbee/)

*English version: [README.md](README.md) · Dokumentation: [Wiki](https://github.com/developeregrem/fewohbee/wiki) · Website: [fewohbee.app](https://www.fewohbee.app)*

FewohBee ist eine kostenlose **Pensionsverwaltung und Hotelsoftware** zum Selbstbetreiben, gemacht
für kleine Unterkünfte: Pensionen, Gästehäuser, Ferienwohnungen, Gruppenunterkünfte, Hostels und
kleine Hotels. Belegungsplan, Online-Buchung, Gäste, Rechnungen und Buchhaltung findest du an einem
Ort, im Browser und auf deinem eigenen Server.

Entstanden ist FewohBee 2014 in einer echten Pension, und dafür ist es bis heute gemacht: für
Gastgeber, nicht für IT-Abteilungen. Du betreibst es selbst und kostenlos, oder wir übernehmen das
für dich in der [FewohBee Cloud](https://www.fewohbee.app).

<p align="center">
  <img src="https://www.fewohbee.app/assets/img/reservation-overview.webp" alt="Belegungsplan von FewohBee mit Reservierungen pro Zimmer" width="820">
</p>

## Funktionen

- 🗓️ **Belegungsplan**: alle Zimmer auf einen Blick, Buchung per Markieren des Zeitraums, Status in eigenen Farben, Zimmersperrungen
- 🌐 **Online-Buchung**: provisionsfreie Direktbuchungen über deine Website, einbettbar, Gastseiten in mehreren Sprachen
- 🔄 **Kalender-Abgleich**: iCal-Synchronisation mit Buchungsportalen in beide Richtungen
- 💶 **Preise**: Saisonzeiten, dynamische Preisregeln und Gastkategorien, etwa für Kinder
- 🧾 **Rechnungen**: PDF-Rechnungen und E-Rechnungen (XRechnung, ZUGFeRD / EN 16931)
- 📒 **Buchhaltung**: Buchungsjournal, Kassenbuch, Import von Kontoauszügen und DATEV-Export
- 🛎️ **Alltag im Betrieb**: Rezeption Checkliste und Housekeeping, Online-Check-in, Kurtaxe, Statistiken
- ⚡ **Automatisierung**: E-Mails, Erinnerungen und Statuswechsel ohne Programmierung, mit visuellem Vorlagen-Editor
- 🔌 **REST-API**: Reservierungen, Verfügbarkeit, Preise, Rechnungen und Statistiken über eine dokumentierte OpenAPI-Schnittstelle, mit Zugriffstoken und fein einstellbaren Rechten
- 🤖 **KI-Assistenten**: einen Assistenten deiner Wahl per MCP anbinden, mit Rechten, die du festlegst
- 🔐 **Sicherheit von Anfang an**: Rollen und Rechte, Passkeys, Single Sign-On (OIDC), DSGVO-Export

👉 [Alle Funktionen im Wiki](https://github.com/developeregrem/fewohbee/wiki#features)

## Schnellstart

Du brauchst nur einen Linux-Server mit Docker. Zwei Befehle, und FewohBee läuft:

```bash
git clone https://github.com/developeregrem/fewohbee-dockerized.git && cd fewohbee-dockerized
sudo ./install.sh
```

Das Installationsskript stellt ein paar Fragen (Hostname, SSL-Zertifikat, Sprache), richtet auf
Wunsch automatische Backups und Updates ein, startet FewohBee und legt deinen Admin-Benutzer an,
gern auch mit Beispieldaten zum Ausprobieren. Danach rufst du deinen Hostnamen im Browser auf und
meldest dich an. Fertig! 🎉

Für macOS, Windows oder den Betrieb hinter einem Reverse Proxy hilft die [Docker-Anleitung](https://github.com/developeregrem/fewohbee/wiki/Docker-Setup). 
Lieber ohne Docker? Dann geht es mit der [manuellen Installation](https://github.com/developeregrem/fewohbee/wiki/Manual-Installation).

## FewohBee übersetzen

FewohBee spricht Deutsch und Englisch, dank der Community auch Griechisch. Jede neue Sprache macht
FewohBee für Gastgeber in einem weiteren Land nutzbar, und genau da kannst du viel bewirken: Du
brauchst keine einzige Zeile Code. Auf Hosted Weblate übersetzt du direkt im Browser, Text für
Text, und schon zehn Minuten helfen. Deine Übersetzungen erscheinen mit dem nächsten Release.

[![Übersetzungsstand](https://hosted.weblate.org/widget/fewohbee/multi-auto.svg)](https://hosted.weblate.org/engage/fewohbee/)

👉 **[Jetzt auf Hosted Weblate übersetzen](https://hosted.weblate.org/engage/fewohbee/)** ·
so funktioniert es: [Übersetzungen im Wiki](https://github.com/developeregrem/fewohbee/wiki/Translations).
Deine Sprache fehlt? Sag uns in einem [Issue](https://github.com/developeregrem/fewohbee/issues) Bescheid.

## Keine Lust auf einen eigenen Server?

Die [FewohBee Cloud](https://www.fewohbee.app) ist dieselbe Software, gehostet in Deutschland, mit
Updates, täglichen Backups und persönlichem Support. Ein Preis für alle Zimmer, keine Provision auf
Buchungen, und 14 Tage kostenlos testen. Jedes Abo hilft, die Open-Source-Entwicklung zu
finanzieren, und selbst betreiben bleibt kostenlos.

## Dokumentation

- 📖 [Benutzerhandbuch](https://www.fewohbee.app/documentation/documentation.html): FewohBee im Alltag bedienen
- 🛠️ [Wiki](https://github.com/developeregrem/fewohbee/wiki): Installation, Konfiguration, Vorlagen, [REST-API](https://github.com/developeregrem/fewohbee/wiki/REST-API) und [KI-Assistenten](https://github.com/developeregrem/fewohbee/wiki/MCP-AI-Assistants)
- 📝 [Release Notes](https://github.com/developeregrem/fewohbee/releases): was jede Version Neues bringt

## Mitmachen

Ideen, Fehlermeldungen, Übersetzungen und Code sind herzlich willkommen:

- 🐛 [Issue anlegen](https://github.com/developeregrem/fewohbee/issues) für Fehler und Ideen
- 🌍 [FewohBee übersetzen](#fewohbee-übersetzen), ganz ohne Programmierkenntnisse
- 🔀 Vor einem Pull Request bitte [AGENTS.md](AGENTS.md) lesen: Dort stehen Architektur,
  Sicherheitsregeln und die erwarteten Tests

Du hast eine Sicherheitslücke gefunden? Dann bitte kein öffentliches Issue: Wie du sie vertraulich
meldest und was die Meldung braucht, steht in [SECURITY.md](SECURITY.md) (englisch).

## Lizenz & Unterstützung

FewohBee ist freie Software unter der [GNU General Public License v3.0](LICENSE). Entwickelt wird
es von Alexander Elchlepp, überwiegend als Ein-Personen-Projekt in der Freizeit. Wenn dir FewohBee
hilft, freut sich das Projekt über einen ⭐ auf GitHub, damit andere es finden, und über eine
[Spende](https://www.paypal.com/donate?hosted_button_id=ZQPG864PB4TBE). Danke!
