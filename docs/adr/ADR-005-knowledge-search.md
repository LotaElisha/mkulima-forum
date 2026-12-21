# ADR-005: Knowledge-base search

Status: proposed, for approval at G0 · 2026-12-21

## Context

The master prompt suggests MySQL full-text search. The database is PostgreSQL 16. Today's search looks for the farmer's whole question as one substring, so it finds almost nothing. PostgreSQL has no Swahili dictionary.

## Decision

Use PostgreSQL for both halves, in one table, `kb_chunks`:

- **Words:** a `tsvector` column with the `simple` configuration and a GIN index, plus `pg_trgm` for misspellings. `simple` does no stemming, which is right when no Swahili stemmer exists. A small synonym table covers local crop and pest names.
- **Meaning:** a `vector` column from the `pgvector` extension with an HNSW index, filled through `EmbeddingInterface`.
- The two rankings are merged by reciprocal rank fusion, after filtering by crop, language and `published`.

Embeddings are optional. With no provider, word search works alone and the reply says when no source was found.

**Swapping it out.** Callers use a `KnowledgeSearch` service that takes a question and returns chunk ids with scores. `embedding_model` is stored on each chunk, so a new model can be filled in beside the old one before switching.

## Consequences

- `pgvector` must be installed on the server. That is one package and one `create extension`, and it needs the owner's approval. R1 can start without it.
- The knowledge base and its index stay in one backup and one transaction.
- This suits tens of thousands of chunks. Beyond about a million, look again.

## Alternatives

- **Meilisearch.** The client library is installed but no server runs. Another service to operate, and the ranking is harder to explain to an agronomist.
- **A hosted vector database.** Another processor of data abroad, with a monthly cost.
