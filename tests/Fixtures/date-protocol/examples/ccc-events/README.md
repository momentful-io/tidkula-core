# CCC Events example fixtures

Read the DATE worked example (ccc-events.md) for the complete mapping and interpretation. All documentation is English; names and summaries are English/German language maps.

The eight files in publications/ are complete independent DATE publications. Service descriptors, initial RPDE pages, a terminal page and search responses use those exact objects. The hypothetical withdrawal and expiry branches in lifecycle/ are independent: each starts from the initial dataset, not from the other branch.

scenarios.json maps example request URLs to local response files and records expected states. It is test support, not a DATE payload. A local fixture server can use this mapping while keeping the wire identities stable. No production network call is necessary to inspect or validate this dataset. Source-detail URLs are references; their document bodies are not required for DATE indexing or document QA.

DATE service, publication and feed URLs use reserved .example origins. Web/export links use reserved example origins; they illustrate source references without claiming deployed DATE support. Fixture metadata and lifecycle actions are illustrative, not verified live event information. The feed license describes only the bundled example metadata, not content downloaded from external links.

Run the package's tools/validate_examples.py to check all wire fixtures and cross-file consistency. This is document QA; it does not demonstrate a working HTTP server.
