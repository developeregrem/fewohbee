# Security policy

## Reporting a vulnerability

Please do not report vulnerabilities in public issues. Report them privately:

- on GitHub via [Report a vulnerability](https://github.com/developeregrem/fewohbee/security/advisories/new), or
- by e-mail to **info (at) fewohbee.app**.

## What a report needs

We accept reports of vulnerabilities that can be exploited in practice, with proof. A report contains:

- the affected version or commit,
- what the attacker needs: no account, or which role (for example read-only reservations or administrator),
- the steps to reproduce it on your own installation,
- a working proof of concept that shows the impact, i.e. what the attacker can read, change or run that they should not.

Reports without a working proof of concept are closed. That includes output from scanners or AI tools that you have not verified yourself.

## Not in scope

The following are not vulnerabilities unless your report shows a concrete attack on FewohBee that exploits them:

- best-practice recommendations: missing or weaker HTTP security headers (Content-Security-Policy, HSTS, X-Frame-Options, Referrer-Policy and the like), cookie flags, missing Subresource Integrity
- the TLS, web server or proxy configuration of an installation, which is up to its operator
- version numbers, banners or server details that are visible
- rate limits, account lockout and password rules, unless you bypass the existing protection
- clickjacking, and CSRF on actions without security impact, such as logging out or switching the language
- self-XSS and anything else that needs the victim to paste or run code themselves
- anything an administrator may do by design, such as writing templates or the custom CSS of the booking page. Escaping a restriction placed on administrators, such as the template sandbox, is in scope
- known vulnerabilities in dependencies, unless you show that FewohBee's use of them is exploitable
- denial of service through traffic volume. A small input that exhausts the server is in scope
- social engineering, phishing, spam and physical attacks
- e-mail domain settings (SPF, DKIM, DMARC) of fewohbee.app

## Testing rules

- Test on your own installation only. [fewohbee-dockerized](https://github.com/developeregrem/fewohbee-dockerized) sets one up in a few minutes and can load sample data.
- **FewohBee Cloud is off limits.** Do not register a trial or test tenant to test with, and do not scan or attack any hosted instance or fewohbee.app. Reports based on tests against it are not accepted. If a vulnerability can only be shown in FewohBee Cloud, describe it and we will verify it ourselves.
- Do not test against installations of other people, and do not access, change or delete data that is not yours.

## What happens next

We confirm that your report has arrived, assess it and keep you informed. Confirmed vulnerabilities are fixed in a release and mentioned in its release notes, naming you if you wish. Please keep the details to yourself until a release with the fix is out.

Only the latest release receives security fixes. A fix usually ships with the next regular release; a separate patch release is made when the risk requires it.

FewohBee is a largely one-person open-source project. There is no bug bounty and no paid rewards.
