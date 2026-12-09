# websms

[![Run unit tests](https://github.com/greenpeace-cee/websms/actions/workflows/unit-tests.yml/badge.svg)](https://github.com/greenpeace-cee/websms/actions/workflows/unit-tests.yml)

Send and receive text messages in CiviCRM using [websms](https://websms.at/) (LINK Mobility).

The extension is licensed under [AGPL-3.0](LICENSE.txt).

## Requirements

* PHP 8.5+
* CiviCRM 6.21+
* Optional: [normalize](https://github.com/greenpeace-cee/com.cividesk.normalize) 2.0+ formats the phone numbers of
  incoming messages.

## Installation (Web UI)

This extension has not yet been published for installation via the web UI.

## Installation (CLI, Git)

Sysadmins and developers may clone the [Git](https://en.wikipedia.org/wiki/Git) repo for this extension and
install it with the command-line tool [cv](https://github.com/civicrm/cv).

```bash
git clone https://github.com/greenpeace-cee/websms.git
cv en websms
```

## Configuration

To configure websms, first [obtain an API token](https://app.websms.com/#/api-admin/access) (not API password!).
Next, in CiviCRM, go to Administer > System Settings > SMS Providers and click on "Add SMS Provider" and
enter the following values:

* **Name:** `websms`
* **Title:** `websms`
* **Username:** `websms` *(Note: This field is not used - you may enter any value)*
* **Password:** paste the API token from the previous step
* **API Type:** `http`
* **API Url:** `https://api.websms.com/`
* **API Parameters:** `key={random_key}` *(Note: this is **not** the API token!)*

The key in the last parameter is used as a simple authentication key for inbound
messages to prevent forgeries. You may skip this step if you're not processing
inbound messages in CiviCRM or want to use a different authentication mechanism
(e.g. IP whitelisting).

You can generate a random value like this (or use another tool of your choice):

    openssl rand -hex 32

To forward incoming messages to CiviCRM, [add a new HTTP(S) forwarding rule](https://app.websms.com/#/trigger/mo/sms)
with the following settings:

* **URL:**
  * On Drupal and Standalone: `https://civicrm.example.org/civicrm/websms/webhook?provider_id={id_of_websms_provider}&key={random_key}`
  * On WordPress: `https://civicrm.example.org/?civiwp=CiviCRM&q=civicrm%2Fwebsms%2Fwebhook&provider_id={id_of_websms_provider}&key={random_key}`
* **Data format**: JSON

Replace `civicrm.example.org` with the hostname of your CiviCRM installation,
`{id_of_websms_provider}` with the ID of the websms provider in CiviCRM (hover
the "Edit" link to see it) and `{random_key}` with the random key you generated
in the previous step. If you haven't configured a key, remove the `&key={random_key}`
bit from the URL.

Incoming messages are recorded as "Inbound SMS" activities. Delivery reports are
confirmed and written to the CiviCRM log.

## Sending

Messages can only be sent to phone numbers in international format, e.g.
`+43 676 1234567`. Numbers in national format or with a `00` prefix are
rejected. Numbers with country code 1 (North America) are sent to the wrong
number: the 1 is removed.

Long messages are split into at most 5 SMS. To change the limit, set
`websms_max_sms_per_message`:

```bash
cv api4 Setting.set +v websms_max_sms_per_message=3
```

## Development

Run the tests in a buildkit/civibuild environment:

```bash
CIVICRM_UF=UnitTests phpunit9
```

Tests for the optional integration with [normalize](https://github.com/greenpeace-cee/com.cividesk.normalize)
run if that extension is available. Set `WEBSMS_TEST_WITHOUT_OPTIONAL_EXTENSIONS=1` to run the tests without it.
