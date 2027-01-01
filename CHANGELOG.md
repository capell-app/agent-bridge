# Changelog

All notable changes to `capell-app/agent-bridge` will be documented in this file.

## Unreleased

- **Upgrade note:** the list of what an assistant asked to confirm for somebody else is shown only to people with the `agent-bridge.view-audit` permission, like the list of what it did. Whoever declines confirmations for other people needs it too. Your own list needs no permission.
- A time that does not exist, such as "25:00 tomorrow", is refused with a plain message.
- Installing through the bridge asks for the same right as the Extensions page.
- **Upgrade note:** the history of what an assistant did for somebody else is shown only to people with the `agent-bridge.view-audit` permission. Give it to everyone who should read it. Your own history needs no permission.
- An approved change that Capell refuses because the page is open elsewhere or was changed in the meantime keeps its approval, and every approved change that fails is in the history.
- The history also shows who made and who revoked an agent key.
- A new agent key offers only permissions that open something to an assistant. Publishing, installing or looking up packages, clearing the cache and changing site settings are gone from the list; existing keys work as before.
- An assistant finds the page that is called exactly what you say, or that has exactly this address, also when many other names contain the word.
- With the admin in German, the example commands are the English ones that the command centre understands, with a note that says so. Speech is recognised in English.
- A search through an assistant says that more pages follow when the largest page of results is full.
- The addresses an assistant is told for a page leave out the ones that are switched off.
- The privacy export and the erasure of a person take in the prompts they saved.
- The summary on a user page no longer counts a revoked key as active, nor its date as the next to expire.
- The health check also looks for the table of uploads.
- The guides name the right version number for updating a draft, and no longer promise saving a scratch copy.

- The record of what assistants did is cleared every day as the settings say. `capell:agent-bridge-prune-audit` was never scheduled.
- A command and a public page need less memory: the Extensions screen is loaded only when somebody opens the admin.
- Looking for, inspecting and installing packages through an assistant follows the right to manage extensions as Capell reads it: with the next release of Core it counts only for somebody who looks after every site.
- Lists, clean-ups and links between tables find their rows through an index. Run the new migration.
- A key stops working when its owner may no longer sign in to the admin. A refusal for that reason has its own message, so it no longer reads like a wrong key.
- When agent keys cannot be read, the health check names the missing table or columns, and the error itself is in the application log. It used to say "run the Agent Bridge migrations" for every fault.
- When an agent changes the title of a page that has a formatted heading, the answer says that visitors still read the old heading, and how to change it.
- A page cloned with a new title does not take the formatted heading of the old title along.
- A note that starts with its own settings is read whole when a line in it ends in a letter such as "х" or "à".
- When something stops a restore, the message says where to look in the page editor: **History**, in the **Publish** panel.
- "Schedule the page to publish at 09:00" means nine o'clock at the page's site, as in the page editor. It was read by the clock of the server. The preview and the result say the day, the time and the time zone.
- A time may be typed as people say it: "09:00 tomorrow", "1 September 2027 at 09:00", "18:00 next Friday". Capell's own examples for scheduling a page were refused as no date.
- The Laravel Boost guide says which commands Boost can preview: only reads that visitors may run. Boost has nobody signed in, so every other command is refused there.
- An assistant, and the Capell AI Command Centre, work with a page's own versions. Versions saved for the page's copy in a workspace are numbered in the same line, so numbers can be missing. Undoing an assistant's change goes back to the page's own version from before it, also when that copy was saved in between. When a version brings back only part of the page, the preview says what stays as it is.
- With Publishing Studio, comparing versions that were saved before Core 1.0.100 needs the permission to edit the page and to restore its versions, as Page History does, and a token also needs the scope to edit pages. Those versions do not say whether they belong to the page or to its copy in a workspace. A token that can only read compares the versions saved from now on.
- Undoing the creation of a page is refused while somebody has a copy of it in a workspace. With Publishing Studio, undoing a change is also refused when the page was last saved before this release; restore that version from the page history, which says what it brings back.
- Undoing an assistant's page change, and rolling a page back, no longer block each other with somebody who creates or moves a page at the same moment.
- The Capell AI Command Centre fits on a phone and a small laptop. Its form ran past the right edge, where nobody could scroll to it.
- Commands now check the person's permission and site. Every command states which permission it needs and which records it checks, and one that does not is refused, for people and for tokens. A list holds only records of the sites the person may see, and a token limited to some sites reads and changes records of those sites only.
- The Capell AI Command Centre opens only for people who may use at least one of its commands, and lists only those.
- Upgrading: a package that registers its own commands adds `access:` to each `CapabilityData` (see "State Who May Use It" in the capability guide); until then its commands are refused. Update AI Creator, Live Chat, Comments and Social Feeds together with Agent Bridge.
- `capell:doctor` lists "Agent Bridge: agents can connect", the check `capell:agent:connect` refuses on, in its output, `--json` and `--install-summary`; the Connect Claude Code guide points to it again.
- Agent Bridge Pro is now part of Agent Bridge and free. Publishing, scheduling, unpublishing, rolling back, cloning and disabling pages, changing page properties, terms, site settings, blueprints and structure, installing packages and clearing the cache are available in the Capell AI Command Centre with no licence. Each action keeps its preview, its confirmation, and a check of the signed-in admin's own permissions, and a key issued to a connected assistant still cannot use them. `capell-app/agent-bridge-pro` is replaced through Composer `replace`, so installed sites upgrade without changes. The `agent-bridge-pro.package-health` check is now `agent-bridge.publishing-capabilities` inside the Agent Bridge health report.
- The "Show Agent Bridge details on users" switch and the Agent Bridge settings screen are removed. User records now always show the Agent Bridge activity summary and its relation managers while the package is installed. A site that had switched the panel off will see it after upgrading; a settings migration deletes the stored value.
- "Ask Capell AI" is now a row in the admin header's Tools menu instead of a header button of its own, and the prompt builder it opens is mounted once at the end of the page. Sites can switch the row off under Admin settings → Admin header. Requires `capell-app/admin` 1.0.92 or later.
- The knowledge server needs a token with the `capell.knowledge.read` scope (or `*`), offered on the token form, and its capability catalogue and schema no longer list class names, policy abilities, required packages or audit events. The knowledge server also serves the README and docs of Capell packages installed under `vendor/capell-app`. Upgrading: give tokens that use the knowledge server the new scope.
- The Laravel Boost preview tool refuses a capability that is not visible on the site server, runs a capability's policy ability for the acting user, and previews a mutating capability only when an ability vouches for the caller. A capability can implement `ResolvesCapabilityPolicySite` so its policy ability is checked in its site's permission team on every entry point, which stops a user whose role is held on that site alone being refused.
- Staff tokens and their audit entries join Privacy Centre exports and erasures: erasing a staff member revokes their tokens, clears the address they were created from, deletes their pending confirmations and clears the browser and address fingerprints on their audit entries.
- A page edit or new draft page from a connected assistant can be undone from its audit entry on the user page. Undo rolls the page back to its version before the change, or deletes the untouched draft. It needs the page's site and permission to roll back or delete pages, and it is refused once the page has changed since or a page has been added under the new draft. Upgrading: run the migration; changes made before it cannot be undone this way.
- Request quotas count a request before deciding, so a burst of concurrent requests can no longer pass the per-token or per-address limit together. The token form offers only the capabilities a token can run. Site state counts are kept to the sites a site-limited token, or an owner assigned to some sites, can reach. A user model without `isGlobalAdmin` or `hasRole` is now refused site access instead of raising an error.
- A token can be limited to chosen sites and capabilities, and given its own requests-per-minute quota, from the Tokens relation on the user page. Site limits narrow every site and page lookup while a capability runs, and capability limits also hide other capabilities from listings and suggestions. The token as stored is checked on every request and confirmation. Upgrading: run the migration; existing tokens stay unlimited.
- High-risk changes from a connected assistant, which include every draft edit and upload, now need the approval of the person the token acts as. They approve or decline the exact preview under Confirmations on their user page in the admin; until then confirming returns `approval_required` and nothing changes. Previews that need approval stay open for an hour (`approval_ttl_minutes`), and `human_approval_risks` chooses which risk levels need it. Upgrading: run the migration; assistants must handle `approvalRequired` in preview responses.
- The knowledge server serves an allowlist. Package documentation is served whole, and application documentation under `README.md` and `docs` only when its front matter sets `agent_knowledge: true`. `agent_knowledge: false` withholds any document, and hidden folders, files over 256 KiB and links outside the application are never served. Upgrading: `public_docs_paths` is replaced by `agent_knowledge.published_paths` and `agent_knowledge.opt_in_paths`; a published config that still sets `public_docs_paths` has those paths treated as opt-in, so mark the documents agents should read.
- Reading a knowledge document returns structured content with its provenance, and package metadata gives repository-relative paths instead of server paths.
- Capability results, Boost previews and audit queries carry a `contentTrust` block naming the fields that hold content written by people, so clients treat them as data rather than instructions.
- Upgrading: tokens that were created without an expiry date now expire 90 days after the upgrade migration runs (the `token_default_lifetime_days` setting). Connected clients keep working until then; rotate or recreate their tokens before that date.
- Every new token expires. The expiry defaults to 90 days and cannot be more than 365 days ahead (`token_maximum_lifetime_days`).
- Token creation IPs are stored as keyed hashes, and existing plaintext values are hashed by a migration.
- Previewed confirmation payloads are stored redacted. Expired confirmations are pruned one day after expiry, and the prune command reports audit entries and confirmations separately.
- Declared the configurable knowledge MCP endpoint and its security middleware in the security inventory.
- Verify token digests in constant time after selecting candidates by a digest prefix; previously issued tokens remain valid.

- Added a machine-readable MCP capability schema resource for agent discovery and compatibility checks.
- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
