# Tidkula Core: documentation

For the installation and a first search, see the [README](../README.md). This page covers everything else:

- [Settings](#settings)
- [Commands](#commands)
- [Operation](#operation)
- [PHP interfaces](#php-interfaces)
- [HTTP addresses](#http-addresses)

The terms Publication, feed and service descriptor are explained in the [DATE protocol](https://momentful.io/date/).

## Settings

All settings belong under `tidkula_core` in `config/packages/tidkula_core.yaml`. They are optional.

### General

| Setting | Default | Meaning |
|---|---|---|
| `service.name` | `Tidkula` | The name of the index: a text, or one text for each language, such as `{ en: Events, de: Veranstaltungen }` |
| `database_path` | `%kernel.project_dir%/var/tidkula.sqlite` | The absolute path of the database |
| `table_prefix` | `tidkula_` | The beginning of all table names |
| `busy_timeout_ms` | `5000` | How long to wait while another process writes to the database, in milliseconds |

### Reading feeds

| Setting | Default | Meaning |
|---|---|---|
| `sources` | none | The publishers to read. Each entry has a `descriptor` and a `publisher`. If a publisher has several feeds, `feed_id` selects one of them. `display_name` shows a publisher under a different name. |
| `sync.max_pages` | `100` | How many pages `tidkula:sync` reads from a feed in one run |
| `sync.max_seconds` | `60` | How long it spends on a feed in one run |
| `sync.retry_delay_seconds` | `60` | How long to wait after a failure. The time doubles with every further failure. For 429, it starts from the largest of this setting, the publisher's poll interval and Retry-After; 503 keeps its separate overload delay. |
| `sync.max_retry_delay_seconds` | `86400` | The longest time to wait after repeated failures, unless Retry-After or the publisher's poll interval requires a longer wait |
| `sync.descriptor_refresh_seconds` | `259200` | How often to read a service descriptor again |
| `http.timeout_seconds` | `10` | How long to wait for a response |
| `http.max_response_bytes` | `2097152` | The size of the largest response to accept; at least 2 MiB. Feed and submission bodies still have a fixed 2 MiB limit after decoding content coding, even with a larger setting. |
| `diagnostics.error_detail` | `true` | Whether `tidkula:status` shows details about errors |

Tidkula trusts the whole origin of a publisher, that is its scheme, host and port, with all paths. Add only publishers to whom this origin belongs. Selecting a feed with `feed_id` does not restrict this.

If a publisher can no longer be reached, its Publications remain visible. They can be hidden after a number of failures in a row and a certain time since the last success. Both must be reached:

| Setting | Default | Meaning |
|---|---|---|
| `source_policy.hide_unreachable` | `false` | Whether to hide the Publications of unreachable publishers |
| `source_policy.failure_threshold` | none | The number of failures in a row |
| `source_policy.stale_after_seconds` | none | The time since the last success, in seconds |

### Search

| Setting | Default | Meaning |
|---|---|---|
| `search.work_budget` | `1000000` | How many rows a search may check in detail. If this is not enough, the search fails. |
| `search.probe_rows` | `4096` | A filter that matches no more rows than this is evaluated first. |
| `search.cursor_lifetime_seconds` | `900` | How long the link to the next page of results is valid |
| `search.unavailable_retry_after_seconds` | `60` | The value of `Retry-After` when search is not available |

The budget applies to each request and counts only the rows that are checked in detail. Reading indexes and sorting cause further work in the database. The budget does not limit the number of simultaneous requests either.

### Offering a feed

Core can offer everything that it has collected as a feed for others.

| Setting | Default | Meaning |
|---|---|---|
| `feed.license_uri` | none | The public address of the terms for the feed. Without this setting, there is no feed. |
| `feed.page_size` | `100` | How many items a page contains; at most 100 |
| `feed.poll_interval` | `60` | How long clients should wait between checks for changes, in seconds; 1 to 86,400 |

### Expired Publications

When a Publication expires, it disappears from search and from the feed, and `tidkula:maintenance` deletes its data. The data can be kept, but this does not make it visible again.

| Setting | Default | Meaning |
|---|---|---|
| `expiry.expired_payload_retention_days` | `0` | How many days to keep the data of expired Publications; `null` keeps it forever |
| `expiry.keep_publication_ids`, `expiry.keep_publishers`, `expiry.keep_content_types` | none | Lists of Publications, publishers and content types whose data is kept forever |
| `expiry.maintenance_batch`, `expiry.feed_reconciliation_batch` | `100` | How many Publications `tidkula:maintenance` or a request to the feed processes at a time |

## Commands

| Command | What it does |
|---|---|
| `tidkula:setup <address>` | Creates the database. The address is the public HTTPS address under which the routes are imported; other applications identify the index by it. To change it later, create the database again. |
| `tidkula:source:load` | Adds new publishers from the settings and checks the descriptors of the existing ones again |
| `tidkula:sync` | Reads the changes of all publishers; with an ID from `tidkula:status`, only of this one |
| `tidkula:status` | Shows the state of all publishers, including errors |
| `tidkula:source:rebuild <id>` | Makes the next `tidkula:sync` read a feed again from the beginning |
| `tidkula:source:remove <id>` | Removes a publisher and its Publications |
| `tidkula:maintenance` | Deletes the data of expired Publications. If there is more to do, it prints the options to continue with. |
| `tidkula:search-index` | Checks the text index; `--rebuild` builds it again |

## Operation

**Publishers.** Publishers can be added and removed while the application is running. To add one, enter it under `sources`, and run `cache:clear` and `tidkula:source:load`. `tidkula:source:load` adds the new publisher and checks the descriptors of the others again. The next `tidkula:sync` reads the new feed. A changed feed starts a replacement scan while existing data remains available; an unreachable or invalid descriptor reports an error and leaves that publisher unchanged. To remove one, delete it under `sources`, and run `cache:clear` and `tidkula:source:remove` with its ID, which `tidkula:status` shows.

**Regular tasks.** Run `tidkula:sync` and `tidkula:maintenance` regularly, for example every five minutes with cron. Each run does a limited amount of work, and the next one continues. Both commands write the time in UTC on each line of their output.

**File permissions.** The web server and the commands need write access to the database and its directory, because SQLite creates more files there. It is easiest to run both as the same user.

**Backup.** Do not copy the database while it is in use. SQLite has a command for this:

```sh
sqlite3 var/tidkula.sqlite ".backup '/path/to/backup.sqlite'"
```

After restoring a backup, run `tidkula:setup` again with the option `--rotate-feed`. It gives the feed a new address, so that its clients start again from the beginning. Otherwise, they would miss changes. Then run `tidkula:sync` until `tidkula:status` shows a new completed sync (`last_success_at`) for every publisher, and only then make the application available again. Until then, it may show content that publishers have withdrawn since the backup.

**Upgrade.** A new 0.0.x release may need a new database. In this case, stop the processes that use it, delete the old one, create it again with `tidkula:setup`, and run `tidkula:source:load` and `tidkula:sync`.

## PHP interfaces

Symfony can inject these interfaces from the namespace `Tidkula\Core\Api` into the services of an application:

| Interface | Purpose |
|---|---|
| `Search\SearchApi` | Search with the parameters of DATE |
| `Browse\BrowseApi` | Lists with page numbers, such as all calendars in alphabetical order |
| `Source\SourceApi` | Publishers, with the same functions as the commands |
| `Feed\FeedApi` | The service descriptor and the feed |
| `System\SystemApi` | Setup and maintenance |

If a class needs several of them, inject `Core` instead: `$core->search()`, `$core->browse()` and so on.

If something goes wrong, the interfaces throw a `Tidkula\Core\Api\Exception\CoreException`. Its `publicDetail` can be shown to visitors; the message itself is only meant for the log.

### Search

A search returns 20 Publications at a time, or up to 100 with `limit`. Their properties have the same names as in DATE, and `canonicalJson` contains the complete JSON document. If there are more results, `nextCursor` leads to the next page:

```php
$query = 'q=festival&dateFrom=2027-06-01&dateUntil=2027-09-01&timezone=Europe/Berlin';
$result = $search->query(SearchRequest::parse($query));

if (null !== $result->nextCursor) {
    $result = $search->query(SearchRequest::parse($query . '&cursor=' . rawurlencode($result->nextCursor)));
}
```

### Lists

Unlike a search, a list has numbered pages. This example shows the second page of all collections, such as calendars, schedules and programmes:

```php
use Tidkula\Core\Api\Browse\BrowseOrder;
use Tidkula\Core\Api\Browse\BrowseRequest;
use Tidkula\Core\Api\Browse\PageWindow;
use Tidkula\Core\Api\Publication\Structure;

$page = $browse->page(new BrowseRequest(
    window: new PageWindow(page: 2, perPage: 50),
    order: BrowseOrder::Name,
    structure: Structure::Collection,
));

foreach ($page->items as $item) {
    echo $item->name->value ?? $item->name->variants['en'] ?? $item->id, PHP_EOL;
}
```

Lists can also be filtered by type, publisher, text, place, date and parent. An item contains the ID, name, event status and concrete time of a Publication; `includePublications: true` adds the Publication itself, with at most 100 entries per page. A list ends after 100 pages, unless `maxPages` is set.

## HTTP addresses

| Address | Content |
|---|---|
| `/date/service` | The service descriptor |
| `/date/search` | Search |
| `/date/feeds/…` | The feed. The service descriptor contains its full address. |

`/date` stands for the prefix of the routes. Web applications on other domains can use these addresses, too. Requests and responses are described in the [DATE protocol](https://momentful.io/date/).
