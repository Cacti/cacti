# Cacti RESTful API

This project provides a RESTful API for accessing Cacti monitoring data. Requests are routed by Cacti's own router, `Cacti\Http\Router` in `lib/Http/`; the routes are in `include/router.php`.

## Overview

The API reads and changes the objects Cacti manages: devices, graphs, data sources, trees, sites, templates and more, and the data of many plugins. Every request carries an API key, and a caller sees and changes only what their Cacti permissions allow.

It follows the same contract as the REST API plugin for Cacti 1.2.x, so a client works against both. Only the base URL differs.

## Turning it on

The API is off until an administrator checks **Enable the REST API** under Settings > REST API. While it is off, every request gets an empty 404.

It accepts only HTTPS unless **Require HTTPS** is cleared, which is meant for testing.

Three permissions control it:

| Permission | Allows |
| --- | --- |
| REST API User | Holding API keys and reading through the API |
| REST API Edit | Making changes, together with the Cacti permission for the object |
| REST API Administration | All keys, usage and limits, and the info, status and plugin paths below |

## Keys

Users with the REST API User permission create, renew and revoke their own keys under API > My API Keys or in their profile. Administrators see every key, usage and limits on the same tab.

A key can also be created on the server. It is shown once:

```bash
php cli/rest_api.php --create-key --user=admin --name="My script" --days=90
```

Send it in a header. A key in the URL is never accepted:

```bash
curl -H "Authorization: Bearer $CACTI_API_KEY" https://cacti.example.com/cacti/api/public/index.php/v1/devices
```

`--scopes=devices,graphs` limits a key to some collections and `--cidrs=192.0.2.0/24` to some networks. `--list-keys` and `--revoke-key=<id>` manage existing keys.

## Endpoints

All endpoints are below the version, `/v1`. The API describes itself for the calling key:

- `GET /v1/` lists the collections.
- `GET /v1/resources` describes every collection and field.
- `GET /v1/openapi.json` is the OpenAPI 3.1 document.
- `GET /v1/restapi.proto` is the protobuf description.

`php cli/rest_api.php --docs` prints the complete reference as Markdown.

### Earlier endpoints

These paths predate API keys. They return whole tables without checking permissions row by row, so they need REST API Administration and a key that is not limited to some collections. Use the collections above in new clients.

#### Info Endpoints
- `GET /v1/info/hosts`  
  Returns a list of hosts.  
  **Allowed query parameters:**  
  - `host_id`
  - `poller_id`
  - `site_id`
  - `template_id`
  - `status`

- `GET /v1/info/host_templates`  
  Returns host template information. Accepts `template_id` as a query parameter.

- `GET /v1/info/graph_list`  
  Returns a list of graphs. Accepts `host_id` as a query parameter.

#### Status Endpoints
- `GET /v1/status/poller_status`  
  Returns poller status. Accepts `poller_id` as a query parameter.

- `GET /v1/status/cacti_status`  
  Returns the status of the Cacti system.

- `GET /v1/status/boost_status`  
  Returns the status of the Cacti Boost system.

- `GET /v1/status/api_db_ping`  
  Checks database connectivity.

- `GET /v1/status/cacti_db_status`
  Returns metrics for the main Cacti database.

#### Plugin Endpoints
- `GET /v1/plugin/thold/thresholds`  
  Returns threshold information from the thold plugin.

- `GET /v1/plugin/thold/status`  
  Returns threshold status information.

## Web server setup

`api/public/index.php` is the only entry point. It works at its own URL, as in the example above, with a short path the web server rewrites to it (set **Short API Path** to match), or with `api/public` as the document root of its own site. A server without `PATH_INFO` support can send the path as `?route=/v1/devices`.

Apache with PHP-FPM drops the `Authorization` header unless `CGIPassAuth On` is set.

## Errors

Errors are `google.rpc.Status` objects under `error`. The `reason` in the first detail is stable and meant for programs; the message is for people. Failures inside Cacti are answered without details and written to the Cacti log.
