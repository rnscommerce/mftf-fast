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
composer config repositories.mftf-fast vcs https://github.com/rnscommerce/mftf-fast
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
| `describe:test <name>` | the test as MFTF holds it merged, as JSON: every file folded, `extends` resolved, steps in MFTF's order, action groups as calls, each group described alongside with its own steps |
| `describe:group <name>` | an action group on its own, in the shape `describe:test` gives each group it calls |
| `describe:operation <entity> <create\|update>` | the body that operation sends for the entity, built by MFTF's own resolver and not sent, as JSON: `body`; `fills`, the entity behind each object of it, by path; and `marks`, by path, what only a run can fill - a `unique` prefix or suffix, a `var` read from the entities a step depends on (its value `null`), and an `env` or `credential` reference, left as written and never decrypted. What MFTF cannot build is its own one line on stderr |
| `operate` | stays running and answers one JSON request per line on stdin with one JSON line on stdout, sending each through MFTF's own persistence as a test's data steps do: `{"do":"create","entity":…,"requires":[keys],"fields":[{"key":…,"value":…,"unique":"prefix"|"suffix"}]}`, `{"do":"get","entity":…,"requires":[keys]}`, `{"do":"update","key":…,"entity":…}`, `{"do":"delete","key":…}` and `{"do":"staged"}`. Each answer carries `ok`, the `operation`, `auth`, `method`, resolved `url`, `request`, `response` and `ms`; a create answers the `key` it staged its created object under (the entity's name, then `2`, `3`…) and `created`, the request merged with the response that later operations fill their `{param}` from. A create's `fields` are a createData's `<field>` overrides, `unique` optional, made unique as the generator makes them. An update and a delete fill theirs from the staged object and from what it was created with, as MFTF's `updateData` and `deleteData` do. Staged objects live as long as the process. A failure is `ok: false` with MFTF's `error` and its `class`; a form post whose `successRegex` missed also carries its `exchange`, the answer's fields with the `page` that came back in place of `response` |
| `run:scratch <file.xml>... [-- <codeception option>...]` | generates and runs the tests the files declare, then removes what it generated: nothing is written into the project and no snapshot ever holds them. Files hold `<tests>` or `<entities>`, and win over a project object of the same name. A scratch entity is for its values only - `createData` looks an entity up as the test runs, so it creates only what the project declares. Codeception runs with `--verbose --steps` and the options after `--`; with `-c`, from that config's folder. Exits with Codeception's code. With `--generate-only` it runs nothing and prints `{"TestName": "<generated Cest PHP>"}` as one JSON line |

`--force` makes MFTF merge every module, enabled or not, so a run with it and
a run without it parse two different corpora and keep a snapshot each. So
does each PHP version that reads the project: `test.php8.3.35.snapshot` and
`test.force.php8.3.35.snapshot` sit beside those of another PHP.
`cache:status --force` describes the ones `generate:tests --force` restores,
`cache:status` the others, and `cache:clear` removes both.

Set `MFTF_FAST_QUIET=1` to silence the one line it prints to stderr about
what it restored and what it snapshotted.

Run it from inside the project: it finds the project by walking up from the
working directory to the first folder that holds `dev/tests/acceptance`. To run
it from elsewhere, set `MFTF_FAST_WORKSPACE` to the project's folder.

## What makes a snapshot stale

A snapshot is keyed on everything that changes what MFTF would have parsed, so
a change to any of it is a miss and one slow run, never a wrong answer:

- the path, size and modification time of every XML file under a `Test/Mftf`
  folder in `vendor` and `app/code`
- the modules enabled in `app/etc/config.php`, in `MAGENTO_BP` where it is set,
  and the ones `MODULE_ALLOWLIST` adds
- whether the run had `--force`
- the MFTF version, the PHP version and `MAGENTO_BP`

That file is also where MFTF's list of enabled modules comes from, with
`MODULE_ALLOWLIST` added to it. MFTF itself would ask the running instance,
through an admin token that needs a one-time password where the instance has
two-factor authentication on. Only where there is no `app/etc/config.php` does
MFTF ask the instance.

Test XML kept anywhere else, `dev/tests/acceptance/tests/functional` included,
is not part of the key. After changing a file there, run `cache:clear`.

`describe:test`, `describe:group` and `cache:warm` do not rebuild a stale test
or action group snapshot: they read again only the tests and action groups the
changed files declare, merged from every file that declares them, and keep the
rest. Describing answers before the patched snapshot is checked against the
schema and saved, so an edit that breaks the schema is described once and
reported by MFTF on the next run. A generation run still rebuilds a stale
snapshot whole.

The `Test/Mftf` folders under `vendor` are found once and kept until
`vendor/composer/installed.json` or a package folder changes; one made by hand
deeper inside an installed package is not seen until then.

A handler that loaded less than the XML declares is not snapshotted, and the
line on stderr says which and what was missing. It happens when a run without
`--force` meets an installation with a module switched off.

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
copy kept anywhere works: the entry point loads its own three classes and then
the project's autoloader, which is all it needs. `ReflectionClass`,
`ReflectionProperty` and `Throwable` are its only dependencies.

The framework need not be the one in vendor either. Whatever bootstrapped MFTF
before the entry point ran - through `auto_prepend_file`, say - is the
framework `FW_BP` names, and the snapshots are keyed on that one. An MFTF kept
outside the project and the project's own share `var/mftf-cache` without ever
restoring each other's graphs.

## Licence

MIT.
