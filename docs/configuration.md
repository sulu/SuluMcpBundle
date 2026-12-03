# Configuration

All bundle configuration lives under the `sulu_mcp` key in `config/packages/sulu_mcp.yaml`. Only `server_url` is required.

## Full reference

```yaml
sulu_mcp:
    # REQUIRED. Public base URL of the Sulu installation. With mcp_path it forms
    # the OAuth issuer and resource identifier and prefixes the discovery URLs.
    server_url: '%env(SULU_MCP_SERVER_URL)%'

    # MCP endpoint path. Default: /admin/mcp
    mcp_path: '/admin/mcp'

    # Opt-in flags for tools with hard-to-reverse side effects.
    # All categories default to false.
    dangerous_tools:
        delete: false        # sulu_content_delete, sulu_tag_delete, sulu_category_delete, sulu_media_delete
        publish: false       # sulu_content_publish, sulu_content_unpublish, sulu_preview_link_revoke, sulu_page_move, sulu_page_reorder
        block_remove: false  # sulu_block_remove
        media_upload: false  # sulu_media_upload

    # Let clients identify themselves with an https URL that serves their metadata (CIMD).
    client_id_metadata_documents:
        enabled: true
        trusted_hosts: [claude.ai, chatgpt.com]   # client_id URLs on these hosts are not marked "not verified" on the consent page

    # Limits applied to sulu_media_upload once dangerous_tools.media_upload is true.
    media_upload:
        allowed_hosts: []     # empty allows any public host

    # Let clients register themselves at the public registration endpoint (RFC 7591).
    dynamic_client_registration:
        enabled: true
```

## Settings

### `server_url` (required)

The publicly reachable base URL of your Sulu installation, e.g. `https://sulu.example.com`. The bundle appends `mcp_path` to it to form the OAuth issuer and the resource identifier the discovery documents advertise, prefixes the advertised OAuth endpoints with it, and composes the MCP server URL printed by `sulu:mcp:create-client` from it. A trailing slash is trimmed.

Use an env var so it differs per environment:

```bash
# .env.local / .env.prod
SULU_MCP_SERVER_URL=https://sulu.example.com
```

### `mcp_path`

The HTTP path serving MCP requests. Default `/admin/mcp`. The `/admin/...` prefix routes the request into Sulu's admin kernel via the standard front-controller mapping, so admin-context services (article preview provider, etc.) are available to the tools. Unlike the routes below, this one is registered by `symfony/mcp-bundle` and so cannot pick up a route import prefix -- it is a full path and has to be kept in sync with the prefix you mount `routing_admin.yaml` under.

The value has to be a literal path: it starts with a `/`, does not end with one, and contains none of `{`, `}`, `%`, `?` or `#`. The container refuses anything else, because the endpoint's listeners match the request path against it for equality -- a route placeholder or a URI delimiter would let the MCP route match one path while the listeners compare another.

If you change `mcp_path`, also update the `pattern` of the `mcp` firewall in your `security.yaml` (see "Required security setup" below) and the URL registered with each MCP client.

## The `symfony/mcp-bundle` server

`symfony/mcp-bundle` serves named MCP servers, each with its own identity, endpoint and set of exposed capabilities. This bundle prepends one called `sulu`, exposing every registered tool and resource over HTTP at `mcp_path`, so everything that bundle leaves to the project is configured under `mcp.servers.sulu` -- `allowed_hosts` below, and the options with a working default (`pagination_limit`, `instructions`, `session`, the protocol revisions the server answers for) that `symfony/mcp-bundle` documents itself.

### Protocol revisions and sessions

The endpoint answers for two kinds of clients on the same path.

- **Revision 2026-07-28 (stateless).** There is no `initialize` handshake and no `Mcp-Session-Id`. Each request carries the protocol version, client info and client capabilities in `params._meta`, and the headers `MCP-Protocol-Version`, `Mcp-Method` and, for `tools/call`, `Mcp-Name`. A client reads the server's capabilities with `server/discover`. Any server behind a load balancer can answer any request, so nothing needs sticky routing or a shared store.
- **Earlier revisions (handshake).** The client opens a session with `initialize` and sends the `Mcp-Session-Id` it gets back. `symfony/mcp-bundle` keeps these sessions in `mcp.servers.sulu.session`. The default `file` store lives in the cache directory and works on one server. With several servers, use the `cache` store. It keeps the sessions in `cache.app`, which Symfony already shares between servers when it is backed by Redis or a database. Or route each client to the same server:

```yaml
# config/packages/mcp.yaml
mcp:
    servers:
        sulu:
            session:
                store: cache
```

The era does not change who is calling. The OAuth bearer token on each request identifies the user, every tool runs under that user's Sulu permissions, and [scope enforcement](#scope-enforcement) is the same.

A 2026-07-28 client sees a few differences. The `GET` stream answers `405`, `ping` is gone, and JSON-RPC batches are refused. `subscriptions/listen` replaces the `GET` stream for list-changed notifications. Its delivery bus is `none` by default (`mcp.servers.sulu.subscriptions.bus`), so a stream stays empty. That is fine here, because the tools are registered at build time and never change while the server runs.

## Routes

The bundle ships its routes in two files, because the two halves are mounted differently. `routing_admin.yaml` carries the OAuth endpoints and takes whichever prefix your project already uses for the rest of the Sulu admin, exactly like every other Sulu bundle. `routing_website.yaml` carries the discovery documents, whose paths RFC 8414 and RFC 9728 anchor in the host's `/.well-known/` namespace and which must therefore never take a route prefix.

```yaml
# config/routes.yaml
sulu_mcp_admin:
    resource: '@SuluMcpBundle/config/routing_admin.yaml'
    prefix: /admin

sulu_mcp_website:
    resource: '@SuluMcpBundle/config/routing_website.yaml'
```

No path inside the bundle hardcodes the prefix, and the code that needs to know a route's URL generates it from the router. The table below assumes the conventional `/admin` prefix.

Keep both imports in a file that is loaded in **every** Sulu context, as above. The discovery documents are served unprefixed and therefore run in the website kernel, but they advertise the OAuth endpoints from `routing_admin.yaml` and generate those URLs from the router. Splitting the two imports into context-specific route files leaves the website kernel without the admin route definitions, and the discovery document fails with a `RouteNotFoundException`.

| Path | Purpose | Authentication |
|---|---|---|
| `/admin/mcp` | MCP transport (JSON-RPC), configurable via `mcp_path` | OAuth bearer token |
| `/admin/mcp/authorize` | OAuth authorization endpoint | Sulu admin session |
| `/admin/mcp/consent/{requestId}` | Consent screen backend (`GET` details, `POST` decision) | Sulu admin session |
| `/admin/mcp/token` | OAuth token endpoint | client credentials / PKCE |
| `/admin/mcp/register` | RFC 7591 dynamic client registration (can be [switched off](#dynamic_client_registrationenabled)) | public |
| `/.well-known/oauth-protected-resource/admin/mcp` | RFC 9728 discovery | public |
| `/.well-known/oauth-authorization-server/admin/mcp` | RFC 8414 discovery | public |

Clients discover `authorize`, `token` and `register` from the authorization-server document, so they need no manual configuration beyond the server URL.

Both discovery documents carry `mcp_path` in their own URL. RFC 9728 section 3 and RFC 8414 section 3.1 locate them by inserting the well-known URI between the host and the path component of the resource identifier and of the issuer, respectively -- here both are the MCP endpoint URL, `server_url` plus `mcp_path` -- and the MCP authorization specification requires clients to try exactly that location first for an issuer that has a path. Changing `mcp_path` moves both routes with it. The insertion rule exists so that one host can serve several protected resources and authorization servers; it keeps the bundle off the bare host-level well-known paths, which belong to the host project.

## Required security setup

The MCP endpoint lives under `/admin/mcp` so its requests reach the admin kernel. Sulu's standard `admin` firewall has the pattern `^/admin(\/|$)`, which also matches the MCP paths -- Symfony applies the *first* firewall whose pattern matches, in declaration order. The MCP firewall therefore must be declared **before** the admin firewall in your `config/packages/security.yaml`:

```yaml
security:
    firewalls:
        # ...any "dev" or static-asset firewalls...
        mcp:
            pattern: ^/admin/mcp/?$
            provider: sulu                 # or whichever provider authenticates Sulu users
            stateless: true
            entry_point: sulu_mcp.authentication_entry_point
            oauth2: true
        admin:
            pattern: ^/admin(\/|$)
            # ...existing admin firewall config...

    access_control:
        # Allow the OAuth discovery, registration and token endpoints through
        # without a session. They authenticate the client themselves.
        - { path: ^/\.well-known/oauth-, roles: PUBLIC_ACCESS }
        - { path: ^/admin/mcp/register$, roles: PUBLIC_ACCESS }
        - { path: ^/admin/mcp/token$, roles: PUBLIC_ACCESS }
        # Require a valid OAuth bearer on the MCP endpoint itself.
        - { path: ^/admin/mcp/?$, roles: IS_AUTHENTICATED_FULLY }
        # ...your existing admin rules...
```

The `mcp` pattern is anchored to the transport path alone. `/admin/mcp/authorize` and `/admin/mcp/consent/...` need the logged-in Sulu user, so they must fall through to the `admin` firewall -- an unanchored `^/admin/mcp` would put them behind the stateless OAuth firewall and break the consent flow. They are covered by your existing `^/admin` access-control rule, and the three public entries above have to precede it.

This setup keeps the MCP traffic stateless (no PHP session cookies), isolated from your form-login / two-factor / HTTP-basic flows on `/admin/...`, and works alongside any extra middleware your host project layers onto the admin firewall.

### OAuth scopes

The server advertises and accepts two fixed scopes:

- `mcp:tools` — call tools (`tools/list`, `tools/call`).
- `mcp:resources` — read resources.

They are contributed to `league_oauth2_server.scopes.available` so they can be granted. The bundle deliberately contributes nothing else to `league_oauth2_server`:

- **`scopes.default` is yours.** league applies it in exactly one place: `AddClientDefaultScopesListener` puts it on a client that is *saved without scopes* (`PRE_SAVE_CLIENT`). At authorize time an empty `scope` parameter falls back to the client's own scopes, not to `default`. Every client this bundle creates -- through the registration endpoint or `sulu:mcp:create-client` -- carries the MCP scopes, so `default` never affects an MCP client and belongs to the project. league still requires you to set it.
- **Token lifetimes and PKCE enforcement are yours.** Configure `access_token_ttl`, `refresh_token_ttl` and `require_code_challenge_for_public_clients` under `league_oauth2_server.authorization_server`. league's own defaults (1 hour, 1 month, PKCE required) apply if you don't.

During OAuth authorization, users authenticate with the normal Sulu admin login and then approve or deny the client on a Sulu admin consent screen. The consent screen shows these scopes and applies the authenticated user's existing Sulu permissions; there is no separate MCP user or permission layer.

#### Scope enforcement

On the MCP endpoint the bundle inspects every access token league issued: `tools/*` methods require `mcp:tools`, `resources/*` methods require `mcp:resources`, and anything else (`server/discover`, `subscriptions/listen`, the handshake methods, the `GET` stream, the session `DELETE`, an unreadable body) requires any one of the two scopes. A JSON-RPC batch (handshake era only) requires every scope its members require. A token the firewall authenticated by other means carries no OAuth scopes and is not inspected.

A token that falls short is answered with `403`, the JSON-RPC error `-32003 Insufficient scope`, and a `WWW-Authenticate: Bearer error="insufficient_scope"` header whose `scope=` names the scopes the request needed -- both scopes in the any-scope case.

#### Coexisting with your own OAuth clients

league runs a single authorization server per application, so token lifetimes, grants and the client table are shared with everything else the project does with OAuth -- which is why the bundle configures none of them. The consent listener only handles the bundle's `sulu_mcp_oauth_authorize` route; if your project has its own `AUTHORIZATION_REQUEST_RESOLVE` listener, guard it by route the same way so neither resolves the other's authorization requests. The registration endpoint writes into that shared client table, only ever with the MCP scopes.

### `dangerous_tools.*`

Booleans gating high-impact tools, keyed by category. Each flag is independent — enable only what you need. The four categories below are built into this bundle; another bundle can gate its own tools under a category of its own by giving a tool method `#[DangerousTool('its_category')]` (see [`DangerousTool`](../src/Domain/Security/DangerousTool.php)) — no change to this bundle is needed for that. An unlisted category defaults to `false`; a category listed in configuration that no tool declares is rejected at compile time (a caught typo, not a silent no-op).

| Flag | Tools enabled when `true` |
|------|---------------------------|
| `delete` | `sulu_content_delete` (content types via `resourceKey`), `sulu_tag_delete`, `sulu_category_delete`, `sulu_media_delete` |
| `publish` | `sulu_content_publish` (content types via `resourceKey`), `sulu_content_unpublish` (content types via `resourceKey`), `sulu_preview_link_revoke`, `sulu_page_move`, `sulu_page_reorder` |
| `block_remove` | `sulu_block_remove` |
| `media_upload` | `sulu_media_upload` |

When a flag is `false`, the corresponding tool services are removed from the container at compile time — they don't appear in MCP `tools/list` and calls fail with "unknown tool" rather than running with an error. To change a flag, edit the YAML and clear the cache (`bin/console cache:clear`).

`media_upload` is the odd one out. `sulu_media_upload` destroys nothing: it imports an image from a URL into a collection. It is gated because it is the only tool that makes the server issue an outbound request to an address the model chose, and that is the operator's decision, not the model's.

### `client_id_metadata_documents.enabled`

Default `true`. Clients may then send an `https://` URL as `client_id`; the server fetches the metadata document there. That is the second place, after `sulu_media_upload`, where the server requests an address a stranger chose, so the fetch is confined: https on the default port only, no IP literals, every resolved address must be public (and the request is pinned to the address that was checked), no redirects, 3 seconds idle and 5 seconds in total, at most 16 KB. Documents declaring a client secret or an authentication method other than `none` are refused. The exception is `private_key_jwt` in a document that also lists `none` as supported (ChatGPT): the server stores that client as public, with PKCE, and never checks a signature. The DNS lookup before the request uses PHP's resolver, which has no timeout of its own, so the 5 seconds start after it has answered. A slow resolver can hold the request longer. Set it to `false` to stop advertising CIMD and stop fetching; DCR keeps working.

A client that identifies itself by URL is public and has no secret, so PKCE is what protects its authorization code. League requires a code challenge from public clients unless you set `require_code_challenge_for_public_clients` to `false` under `league_oauth2_server.authorization_server`. Keep it on when CIMD is enabled.

Every URL client is stored as a row in League's client table, with a record in `sulu_mcp_cimd_client` that holds its URL, the user who first added it and the time of the last successful fetch. A user can add 20 new URL clients per day. A stored client keeps working at the token endpoint for 30 days after its last successful fetch. Every authorization that fetches the document again starts the 30 days anew. Run `bin/console sulu:mcp:cleanup-clients` from cron to remove the clients that ran out. `--dry-run` lists them first.

`CimdClientManager` decorates League's client manager for the whole application, also when CIMD is switched off. It then passes everything on, with one exception: an authorization request cannot name a client by the `cimd_` identifier it is stored under.

#### Upgrading

The table `sulu_mcp_cimd_client` is new. Create a migration with `bin/console doctrine:migrations:diff` or run `doctrine:schema:update`.

CIMD is on by default. The metadata of the authorization server now contains `client_id_metadata_document_supported: true`, so claude.ai registers with a URL instead of through dynamic client registration on its next connection. Clients that are already registered keep working. Set `client_id_metadata_documents.enabled` to `false` to keep the old behaviour.

### `client_id_metadata_documents.trusted_hosts`

Default `[claude.ai, chatgpt.com]`. The consent page shows a URL client as `Name (host, not verified)`, because the name is whatever the owner of the document wrote and anyone can host a document that calls itself "Claude". Clients on a trusted host are shown as `Name (host)` instead.

A list you set replaces the default, so name every host you want. An empty list marks every URL client:

```yaml
sulu_mcp:
    client_id_metadata_documents:
        trusted_hosts: []
```

Entries are bare host names. The match is exact, so `claude.ai` does not cover `evil.claude.ai`. A host you trust has to be one where only the vendor can publish: every URL on it counts, not just the vendor's own metadata document.

### `media_upload.*`

How `sulu_media_upload` behaves once it exists. Deliberately a separate node: `dangerous_tools` stays a list of on/off switches.

| Setting | Default | Meaning |
|---------|---------|---------|
| `allowed_hosts` | `[]` | Hosts the tool may download from, redirect targets included. Empty allows any public host. |

There is no separate size limit. The download stops once it has read `sulu_media.upload.max_filesize` megabytes, counted against the bytes that actually arrive rather than the `Content-Length` the remote claims. Fetching more than the project is willing to store would only be refused by `FileValidator` a moment later, so the two cannot drift apart.

Whatever `allowed_hosts` says, the download is confined: only `http` and `https`, at most three redirects, a bounded duration, and no private, loopback, link-local or reserved address. Redirects are followed one hop at a time and every hop is held to all of these rules, so an allowed host cannot redirect the server to one you did not name. The mime type is determined from the downloaded bytes, not from the `Content-Type` header, and only `image/jpeg`, `image/png`, `image/gif`, `image/webp`, `image/avif` and `image/svg+xml` are accepted. The file is then put through Sulu's registered file inspectors, so an SVG carrying a `<script>`, an external reference or a data URI is refused by `SvgFileInspector` exactly as it would be in the administration interface. Sulu runs those inspectors from `UploadFileSubscriber`, over `$request->files`, which a file assembled in PHP never passes through; the tool therefore invokes them itself, and any inspector a project registers applies to an MCP import too. `sulu_media`'s blocked mime types still apply on top, because the file is stored through `MediaManager` like any other upload.

### `dynamic_client_registration.enabled`

Default `true`. Clients such as Claude Code and Codex register themselves through the public `POST /admin/mcp/register` and each registration stores a new client. Set it to `false` to stop advertising the `registration_endpoint` in the authorization server metadata and to answer the endpoint with `404`. Clients created with `sulu:mcp:create-client` keep working. Clients that rely on DCR can no longer register, so they need one of those. The switch does not touch clients that registered earlier. They stay in the client store and can keep connecting until you remove them.

### Allowed hosts

`symfony/mcp-bundle` wraps the transport in the MCP SDK's DNS rebinding protection. Left unconfigured it keeps the SDK default, which accepts only `localhost`, `127.0.0.1` and `[::1]`. A server reachable under its own domain therefore answers every client request with `403 Forbidden: Invalid Host header.` -- after the OAuth handshake has already succeeded, and without writing anything to the Symfony log. Clients report this as rejected credentials. Name the public host on the `sulu` server:

```yaml
# config/packages/sulu_mcp.yaml
mcp:
    servers:
        sulu:
            http:
                allowed_hosts:
                    - '%env(key:host:url:SULU_MCP_SERVER_URL)%'
                    - localhost
                    - 127.0.0.1
                    - '[::1]'
```

Deriving the first entry from `SULU_MCP_SERVER_URL` keeps it correct per environment, and the loopback entries keep local development working. A request that carries an `Origin` header is checked against the same list and rejected with `Forbidden: Invalid Origin header.` instead.

`allowed_hosts: false` switches the protection off entirely. Prefer naming the host: the protection is what stops a page in a developer's browser from steering that browser into a local MCP server.

## The agent tool (`symfony/ai-agent`)

With `symfony/ai-agent` installed, `sulu_content_search` is also available as an agent tool. Its description and its `resourceKey` parameter list the registered resource keys. A decorator of `ai.tool_factory` fills them in when the toolbox builds the tool.

An agent in `config/packages/ai.yaml` that lists the tool with its own `name` and `description` bypasses that decorator. The AI bundle builds such a tool from the agent's own memory factory, ahead of `ai.tool_factory`, so the model sees the raw `{searchableResourceKeys}` placeholder. List the tool without them to get the expanded text:

```yaml
ai:
    agent:
        content:
            tools:
                - service: 'Sulu\Mcp\UserInterface\Agent\Tool\ContentSearchTool'
```

If you need your own description, write the resource keys into it by hand. The `resourceKey` parameter description is built from the tool's `#[Schema]` attribute on this path, so it keeps the raw `{searchableResourceKeys}` placeholder as well.

## Recommended profiles

**Read-only / staging** — leave `dangerous_tools` at defaults. The AI can read everything and create drafts, but cannot publish, delete or restructure the page tree.

```yaml
sulu_mcp:
    server_url: '%env(SULU_MCP_SERVER_URL)%'
```

**Editorial workflow** — let the AI publish but not delete:

```yaml
sulu_mcp:
    server_url: '%env(SULU_MCP_SERVER_URL)%'
    dangerous_tools:
        publish: true
```

**Full agent control** — only on accounts you trust to act autonomously:

```yaml
sulu_mcp:
    server_url: '%env(SULU_MCP_SERVER_URL)%'
    dangerous_tools:
        delete: true
        publish: true
        block_remove: true
        media_upload: true
```

## Verifying

After changing config, clear the cache and inspect the registered MCP tools:

```bash
bin/console cache:clear
bin/console debug:container --tag=mcp.tool
```

The list reflects the active `dangerous_tools` configuration. `bin/console debug:mcp --server=sulu` prints the same registry with handlers and descriptions, but filtered by what the current user may call -- on the CLI there is none, so it shows the two tools that need no permission.
