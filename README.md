# FewohBee — open-source property management for guesthouses, B&Bs and holiday rentals

[![License: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg)](LICENSE)
[![Latest release](https://img.shields.io/github/v/release/developeregrem/fewohbee)](https://github.com/developeregrem/fewohbee/releases)
[![Translation status](https://hosted.weblate.org/widget/fewohbee/svg-badge.svg)](https://hosted.weblate.org/engage/fewohbee/)

*Deutsche Version: [README.de.md](README.de.md) · Documentation: [Wiki](https://github.com/developeregrem/fewohbee/wiki) · Website: [fewohbee.app](https://www.fewohbee.app/en/)*

FewohBee is a free, self-hosted **property management system (PMS)** for small accommodation
businesses: guesthouses, B&Bs, holiday apartments, group houses, hostels and small hotels. Your
occupancy calendar, online bookings, guests, invoices and accounting live in one place, in your
browser, on your own server.

It has been built since 2014 in and for a real guesthouse, so it is meant to be run by hosts, not
by IT departments. Run it yourself for free, or let us host it for you in [FewohBee Cloud](https://www.fewohbee.app/en/).

<p align="center">
  <img src="https://www.fewohbee.app/assets/img/reservation-overview.webp" alt="FewohBee occupancy calendar with reservations per room" width="820">
</p>

## Features

- 🗓️ **Occupancy calendar**: all rooms at a glance, book by selecting a period, statuses in your own colours, room blocks
- 🌐 **Online booking**: commission-free direct bookings from your website, embeddable, guest pages in several languages
- 🔄 **Calendar sync**: two-way iCal sync with booking portals
- 💶 **Prices**: seasons, dynamic price rules and guest categories such as children
- 🧾 **Invoices**: PDF invoices and e-invoices (XRechnung, ZUGFeRD / EN 16931)
- 📒 **Accounting**: booking journal, cash book, bank statement import and DATEV export
- 🛎️ **Day-to-day operations**: front desk and housekeeping lists, online check-in, tourist tax reports, statistics
- ⚡ **Automation**: emails, reminders and status changes without code, with a visual template editor
- 🔌 **REST API**: reservations, availability, prices, invoices and statistics through a documented OpenAPI interface, with scoped access tokens
- 🤖 **AI assistants**: connect an assistant of your choice via MCP, with permissions you control
- 🔐 **Secure by design**: roles and permissions, passkeys, single sign-on (OIDC), GDPR export

👉 [All features in the Wiki](https://github.com/developeregrem/fewohbee/wiki#features)

## Quick start

All you need is a Linux server with Docker. Two commands get FewohBee running:

```bash
git clone https://github.com/developeregrem/fewohbee-dockerized.git && cd fewohbee-dockerized
sudo ./install.sh
```

The installer asks a few questions (host name, SSL certificate, language), can set up automatic
backups and updates for you, starts FewohBee and creates your admin user, optionally with sample
data to explore. Then open your host name in the browser and log in. That's it! 🎉

On macOS or Windows, or behind a reverse proxy, follow the [Docker setup guide](https://github.com/developeregrem/fewohbee/wiki/Docker-Setup). 
Prefer installing without Docker? See [Manual installation](https://github.com/developeregrem/fewohbee/wiki/Manual-Installation).

## Help translate FewohBee

FewohBee speaks German and English, and thanks to the community also Greek. Every new language
opens it up to hosts in another country, and that is where you can make a real difference: you
don't need to write a single line of code. On Hosted Weblate you translate right in your browser,
one text at a time, and even ten minutes help. Your translations ship with the next release.

[![Translation status](https://hosted.weblate.org/widget/fewohbee/multi-auto.svg)](https://hosted.weblate.org/engage/fewohbee/)

👉 **[Start translating on Hosted Weblate](https://hosted.weblate.org/engage/fewohbee/)** ·
how it works: [Translations in the Wiki](https://github.com/developeregrem/fewohbee/wiki/Translations).
Is your language missing? Let us know in an [issue](https://github.com/developeregrem/fewohbee/issues).

## Don't want to run a server?

[FewohBee Cloud](https://www.fewohbee.app/en/) is the same software, hosted in Germany, with
updates, daily backups and personal support. One price for all rooms, no commission on bookings,
and a free 14-day trial. Every subscription helps fund the open-source development, and
self-hosting stays free.

## Documentation

- 📖 [User manual](https://www.fewohbee.app/en/documentation/documentation.html): how to use FewohBee
- 🛠️ [Wiki](https://github.com/developeregrem/fewohbee/wiki): installation, configuration, templates, [REST API](https://github.com/developeregrem/fewohbee/wiki/REST-API) and [AI assistants](https://github.com/developeregrem/fewohbee/wiki/MCP-AI-Assistants)
- 📝 [Release notes](https://github.com/developeregrem/fewohbee/releases): what's new in each version

## Contributing

Ideas, bug reports, translations and code are all welcome:

- 🐛 [Open an issue](https://github.com/developeregrem/fewohbee/issues) for bugs and feature ideas
- 🌍 [Translate FewohBee](#help-translate-fewohbee) into your language, no coding needed
- 🔀 For pull requests, please read [AGENTS.md](AGENTS.md) first: it describes the architecture,
  security rules and tests the project expects

Found a security issue? Please don't open a public issue: [SECURITY.md](SECURITY.md) explains how to
report it privately and what a report needs.

## License & support

FewohBee is free software under the [GNU General Public License v3.0](LICENSE). It is developed by
Alexander Elchlepp, a largely one-person project built in free time. If FewohBee is useful to you, 
a ⭐ on GitHub helps others find it, and a [donation](https://www.paypal.com/donate?hosted_button_id=ZQPG864PB4TBE) keeps it going. Thank you!
