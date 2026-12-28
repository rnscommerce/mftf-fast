# mftf-fast

A drop-in for `vendor/bin/mftf` that makes generating one test take seconds
instead of half a minute.

MFTF re-parses the whole XML corpus on every invocation. References are flat
global names with no module qualifier, so every handler builds a registry of
every object before it can resolve any one of them, and nothing is kept
between runs. `mftf-fast` snapshots the parsed handlers into `var/mftf-cache`
and puts them back on the next run.

Generating one test on Magento Open Source 2.4.7-p10 with MFTF 4.7.6:

| | |
| --- | --- |
| `vendor/bin/mftf` | 31 s |
| `mftf-fast`, first run, which parses and snapshots | 26 s |
| `mftf-fast`, every run after | 2 to 4 s |

## Install

The package is not on Packagist, so Composer is told where it lives first:

```
composer config repositories.mftf-fast git https://github.com/rnscommerce/mftf-fast
composer require --dev rnscommerce/mftf-fast
```

Then use `vendor/bin/mftf-fast` wherever you would use `vendor/bin/mftf`:

```
vendor/bin/mftf-fast generate:tests AdminLoginSuccessfulTest
vendor/bin/mftf-fast run:test AdminLoginSuccessfulTest
```

Every MFTF command works. The first run parses and snapshots; every run after
that restores. These commands are its own:

| Command | What it does |
| --- | --- |
| `cache:status` | which handlers are snapshotted, and whether the snapshots are still valid |
| `cache:warm` | parse everything now and snapshot it |
| `cache:clear` | remove the snapshots |

`--force` makes MFTF merge every module, enabled or not, so a run with it and
a run without it parse two different corpora and keep a snapshot each. So
does each PHP version that reads the project: `test.php8.3.35.snapshot` and
`test.force.php8.3.35.snapshot` sit beside those of another PHP.
`cache:status --force` describes the ones `generate:tests --force` restores,
`cache:status` the others, and `cache:clear` removes both.

## Settings

It reads and generates as MFTF does unless one of these is set, in the
environment or in the project's `.env`, which wins:

| Setting | What it does |
| --- | --- |
| `MFTF_FAST_MODULES_FROM_CONFIG=1` | takes the enabled modules from Magento's `app/etc/config.php`, where MFTF asks the running instance through an admin token. Generating then needs no instance, no admin password and no one-time password, as in a CI build. `MODULE_ALLOWLIST` is still added. Where there is no `app/etc/config.php`, the instance is asked |
| `MFTF_FAST_SKIP_SCHEMA=1` | does not check XML files against MFTF's schema, so one invalid file does not stop the whole project |
| `MFTF_FAST_CACHE_DIR` | where the snapshots are kept, in place of `var/mftf-cache` |
| `MFTF_FAST_QUIET=1` | silences the one line printed to stderr about what was restored and what was snapshotted |

Run it from inside the project: it finds the project by walking up from the
working directory to the first folder that holds `dev/tests/acceptance`. To run
it from elsewhere, set `MFTF_FAST_WORKSPACE` to the project's folder.

## Where it differs from MFTF

Errors MFTF raises while it parses and then carries on from, such as two tests
sharing a title, are kept with the snapshot. A run that restores reports them,
writes them to `mftf.log` and exits with 1, as MFTF does.

Notices that never change the exit code, such as deprecations and naming
violations, are reported only by the run that parsed.

A snapshot 5.0.0 saved does not hold every one of those errors. Run
`cache:clear` once after updating from it.

## What makes a snapshot stale

A snapshot is keyed on everything that changes what MFTF would have parsed, so
a change to any of it is a miss and one slow run, never a wrong answer:

- the path, size and modification time of every XML file under a `Test/Mftf`
  folder in `vendor` and `app/code`, under
  `dev/tests/acceptance/tests/functional`, and in each of `CUSTOM_MODULE_PATHS`
- the modules enabled in `app/etc/config.php`, in `MAGENTO_BP` where it is set,
  and the ones `MODULE_ALLOWLIST` adds
- whether the run had `--force`, `MFTF_FAST_SKIP_SCHEMA` or
  `MFTF_FAST_MODULES_FROM_CONFIG`
- the MFTF version, the PHP version and `MAGENTO_BP`

Test XML kept anywhere else is not part of the key. After changing a file
there, run `cache:clear`.

`cache:warm` does not rebuild a stale test or action group snapshot: it reads
again only the tests and action groups the changed files declare, merged from
every file that declares them, and keeps the rest. A generation still rebuilds
a stale snapshot whole.

The `Test/Mftf` folders under `vendor` are found once and kept until
`vendor/composer/installed.json` or a package folder changes; one made by hand
deeper inside an installed package is not seen until then.

MFTF's own list of which folder each enabled module keeps its tests in is kept
beside the snapshots, so a run that has to read some of the XML again does not
also walk `vendor` for it. It is made again when a module is switched on, off,
added, removed or moved in the order of `app/etc/config.php`, or when Composer
installs something.

By default MFTF asks the instance which modules are on, and the key reads
`app/etc/config.php`. Where `MAGENTO_BASE_URL` is an instance installed
somewhere else, run `cache:clear` after switching a module on or off there.

Snapshots are written with igbinary when the extension is there, and with
`serialize` when it is not. igbinary is worth installing: it stores the test
registry in 12 MB against 152 MB, and reads it back in a third of the time.

## Which MFTF

Any from 4.0 up. The package reflects on whatever framework is loaded rather
than naming its shapes, and the snapshots are keyed on that framework's
version, so an upgrade is a clean miss and one slow run, never a wrong answer.
Measured on MFTF 4.7.6 and 5.3.0.

## Outside a project

The package does not have to be installed in the project it runs against. A
copy kept anywhere works: the entry point loads its own classes and then
the project's autoloader, which is all it needs. `ReflectionClass`,
`ReflectionProperty` and `Throwable` are its only dependencies.

The framework need not be the one in vendor either. Whatever bootstrapped MFTF
before the entry point ran - through `auto_prepend_file`, say - is the
framework `FW_BP` names, and the snapshots are keyed on that one. An MFTF kept
outside the project and the project's own share `var/mftf-cache` without ever
restoring each other's graphs.

## Licence

MIT.
