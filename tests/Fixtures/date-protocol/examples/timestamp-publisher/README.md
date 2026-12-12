# Minimal timestamp publisher fixtures

Four independent Collection Publications use only the required fields. All share
one source timestamp and original revision. The feed returns two per page, ordered
by timestamp and full Publication ID; the tail repeats its exact request URL.

The descriptor has a bilingual publisher name, core/RPDE offered profiles and one
short feed URL. These are offline sample responses, with a fixed illustrative
generation. The package guide at `docs/minimal-publisher.md` explains
explicit deletions and committed visibility in a stable timestamp feed. The deleted-a,
deleted-b and deleted-tail responses form a later two-page removal branch; no
original Publication data appears in a deleted item.

The manifest checks each Publication and page independently. The offline publisher
check also verifies that page payloads match these originals and that the equal
timestamps cross the page boundary without duplicate IDs. CC BY 4.0, as in the
package license.
