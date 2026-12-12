<p align="center">
  <a href="https://tidkula.org/">
    <img src="docs/assets/logo/tidkula.svg" alt="Tidkula logo" width="64">
  </a>
</p>

# Tidkula Core

[![CI](https://github.com/momentful-io/tidkula-core/actions/workflows/ci.yml/badge.svg)](https://github.com/momentful-io/tidkula-core/actions/workflows/ci.yml)
[![Latest version](https://img.shields.io/packagist/v/tidkula/core)](https://packagist.org/packages/tidkula/core)
[![PHP version](https://img.shields.io/packagist/dependency-v/tidkula/core/php)](https://packagist.org/packages/tidkula/core)
[![License: MPL-2.0](https://img.shields.io/badge/license-MPL--2.0-blue)](LICENSE)

Tidkula Core is a Symfony bundle that makes public temporal content – like calendars, events and schedules – searchable. It reads the feeds of selected publishers, stores a short description of each temporal entry in an SQLite database, and answers search queries in PHP and over HTTP. The content itself stays with the publishers.

Feeds and search follow the [DATE protocol](https://momentful.io/date/). For a ready-made web application, see [Tidkula UI](https://github.com/momentful-io/tidkula-ui). Both are part of [Momentful I/O](https://momentful.io/mission/), an open-source initiative that builds open infrastructure for temporal content.

> [!WARNING]
> **Experimental alpha.** Interfaces, settings and the database can change in any 0.0.x release, and there is no upgrade path between these releases. Production use is not recommended yet.

## Requirements

- PHP 8.3 or later with the extensions `intl`, `mbstring` and `pdo_sqlite`
- Symfony 7.4, or 8.1 or later
- SQLite with FTS5 and its trigram tokenizer, on a local disk

## Installation

```sh
composer require tidkula/core
```

Symfony Flex registers the bundle. Without Flex, add it to `config/bundles.php`:

```php
Tidkula\Core\TidkulaCoreBundle::class => ['all' => true],
```

Enter the publishers to read. `descriptor` is the address of a publisher's service descriptor, and `publisher` is the `id` that it contains:

```yaml
# config/packages/tidkula_core.yaml
tidkula_core:
    sources:
        - descriptor: https://publisher.example/date/service
          publisher: https://publisher.example/date
```

To offer search over HTTP, import the routes:

```yaml
# config/routes/tidkula.yaml
tidkula:
    resource: '@TidkulaCoreBundle/config/routes.php'
    prefix: /date
```

Make sure that Symfony's `APP_SECRET` is not empty, because Core signs the links to further search results with it. Then create the database with the public address of the routes, and read the feeds:

```sh
php bin/console tidkula:setup https://index.example/date
php bin/console tidkula:source:load
php bin/console tidkula:sync
```

Run `tidkula:sync` again to fetch what has changed since the last run.

## Usage

In PHP, let Symfony inject the `SearchApi`:

```php
use Tidkula\Core\Api\Search\SearchApi;
use Tidkula\Core\Api\Search\SearchRequest;

final readonly class FestivalList
{
    public function __construct(private SearchApi $search) {}

    public function show(): void
    {
        $result = $this->search->query(SearchRequest::parse('q=festival&limit=20'));

        foreach ($result->items as $publication) {
            echo $publication->record->url, PHP_EOL;
        }
    }
}
```

The same search over HTTP:

```sh
curl 'https://index.example/date/search?q=festival&limit=20'
```

Both accept the [search parameters of DATE](https://momentful.io/date/0.0.1/#81-search-request). The [documentation](docs/index.md) describes the settings, the commands and the other interfaces.

## Status

Version 0.0.1 reads the feeds of publishers. It does not read other indexes yet, and it does not accept submissions. It has not been used in production yet.

## Contributing

Bug reports and pull requests are welcome. Please read the [contributing guide](https://github.com/momentful-io/.github/blob/main/CONTRIBUTING.md) and the [code of conduct](https://github.com/momentful-io/.github/blob/main/CODE_OF_CONDUCT.md).

To set up the project and run its tests and checks:

```sh
git clone https://github.com/momentful-io/tidkula-core.git
cd tidkula-core
composer install
composer test
composer analyse
composer format:check
```

The public interfaces are in `src/Api/`, the program logic in `src/Domain/`, database and HTTP access in `src/Infrastructure/`, and commands and controllers in `src/Adapter/`.

## Security

Please report vulnerabilities privately, as described in the [security policy](https://github.com/momentful-io/.github/blob/main/SECURITY.md).

## License

Copyright © 2026 Yoveno GmbH and contributors.

Tidkula Core is free software under the [Mozilla Public License 2.0](LICENSE). [NOTICE.md](NOTICE.md) lists material under other licenses. The software license does not cover the Tidkula name and logo; see [BRANDING.md](BRANDING.md).
