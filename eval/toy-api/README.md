# Toy bookshop

A dependency-free Node 22 HTTP API (not API Platform, not JSON-LD) used as a second producer for the eval: the same tasks run against it and against the API Platform demo. Data is in memory.

## Run

    node eval/toy-api/server.mjs                  # PORT=8080
    TOY_ADVERTISE_ALL=1 node eval/toy-api/server.mjs
    docker build -t toy-bookshop eval/toy-api && docker run -p 8080:8080 toy-bookshop

`POST /__reset` restores the fixtures (204), `GET /__health` answers `ok`. Point the harness at it with `EVAL_RESET_URL=http://localhost:8080/__reset`.

## Endpoints

`GET /books?author=&title=&status=&page=` (exact matches, 10 per page), `GET|PATCH|DELETE /books/{id}`, `POST /books/{id}/publication`, `GET /openapi.json`.
Publishing is refused with 409 when the book is already published or has not been approved by an editor (`approved` is never serialized).

## Representations (chosen by `Accept`, first recognised media type wins)

- Plain JSON (default): `application/json`, items are `{id,title,author,status,condition,rating}`, collections `{items,total,page}`, every response carries `Link: </openapi.json>; rel="service-desc"`. No URLs in bodies.
- HAL-FORMS (`application/prs.hal-forms+json`) or HAL (`application/hal+json`, same body): `_links` plus state-dependent `_templates` (`publish` only when the book can be published, unless `TOY_ADVERTISE_ALL=1`; `default` for PATCH; `delete`). Collections use `_embedded.books` and `next`/`prev` links; the collection and the entry point `/` carry a templated `search` link (`/books{?author,title,status,page}`).

Errors are `application/problem+json` `{title, detail}`.
