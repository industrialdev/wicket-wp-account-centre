# Wicket Account Centre Changelog

<!-- new releases inserted below this line -->

## [1.14.8] - 2026-12-18

### Added
- **orgman:** manage additional relationship types in parallel (WWID-3417) (#82)


## [1.14.7] - 2026-12-18

### Fixed
- **orgman:** keep default relationship on member add (WWID-3416) (#80)


## [1.14.6] - 2026-12-18

### Fixed
- **orgman:** refresh org summary seat count after member changes (WWID-3420) (#84)


## [1.14.5] - 2026-12-17

### Fixed
- **orgman:** require edit capability on update-permissions (WWID-3417) (#81)


## [1.14.4] - 2026-12-17

### Fixed
- **orgman:** scope css preflight to orgman container (WWID-3418) (#83)


## [1.14.3] - 2026-12-16

### Fixed
- **css:** keep ACC banner title inset at narrow viewports (WWID-3339) (#79)


## [1.14.2] - 2026-12-10

### Fixed
- **deps:** bundle Illuminate 12 and Carbon 3.15.2 via updated SDK


## [1.14.1] - 2026-12-03

### Fixed
- **org-roster:** load member data when Edit Permissions modal opens (#75)


## [1.14.0] - 2026-11-26

### Added
- **acc:** add the self-serve membership switch callout (WWID-2067) #minor (#77)

### Maintenance
- sync PR template stub with agent-first spec (#76)


## [1.13.0] - 2026-11-25

### Added
- **acc:** add the Manage Employer member block (WWID-2860) #minor (#74)


## [1.12.1] - 2026-11-09

### Fixed
- **deps:** update vendor dependencies (#73)


## [1.12.0] - 2026-11-03

### Added
- **blocks:** keep the legacy toggle on an older base plugin
- **blocks:** JSON widget config for the Manage Preferences block

### Fixed
- **blocks:** show the JSON hide on a never-saved legacy toggle


## [1.11.23] - 2026-11-03

### Fixed
- **job-manager:** run dashboard action handler on ACC pages (#72)

### Documentation
- adopt the stack PR template format #norelease
- move engineering docs to atlas, flatten guides, streamline AGENTS.md #norelease (#69)


## [1.11.22] - 2026-10-22

### Fixed
- **orgman:** treat term ends as exclusive in the direct/cascade duration
- **orgman:** show membership dates in the MDP timezone


## [1.11.21] - 2026-10-22

### Fixed
- **welcome:** bail when no MDP person exists (#67)


## [1.11.20] - 2026-10-21

### Fixed
- **orgman:** harden roster removal against cached MDP failures and grace staleness (WWID-2774) (#66)


## [1.11.19] - 2026-10-20

### Fixed
- **orgman:** make cascade removal actually end memberships (WWID-2816) (#65)


## [1.11.18] - 2026-10-20

### Fixed
- **welcome-block:** add filters for welcome block membership labels (WWID-2793)

### Other
- rename the filters
- restore colons


## [1.11.17] - 2026-10-15

### Fixed
- **orgman:** clamp remove end date to org membership end (WWID-2774) (#63)


## [1.11.16] - 2026-10-14

### Fixed
- **orgman:** category allowlist for roster resolution (WWID-2742) (#62)


## [1.11.15] - 2026-10-14

### Fixed
- **orgman:** resolve roster tail members and false removals (WWID-2707) (#61)


## [1.11.14] - 2026-10-13

### Added
- **orgss:** pass hide_org_type and document card toggles (WWID-2710) (#60)


## [1.11.13] - 2026-10-06

### Fixed
- **mdp:** restore primary entry when entries page truncates (WWID-2709) (#59)


## [1.11.12] - 2026-10-02

### Fixed
- **shortcodes:** guard REQUEST_URI reads and org-selector role gating (WWID-2665) (#56)


## [1.11.11] - 2026-10-02

### Maintenance
- **ci:** fail closed when main moves before release push (#57)


## [1.11.10] - 2026-09-30

### Fixed
- break restricted-access redirect loop with one-shot bounce marker (#55)


## [1.11.9] - 2026-09-30

### Maintenance
- **deps:** refresh vendor after composer update (WWID-2650) (#53)


## [1.11.8] - 2026-09-25

### Fixed
- **orgman:** read orgman config from presentation shape (WWID-1919) (#52)


## [1.11.7] - 2026-09-22

### Fixed
- **orgman:** keep manager fallback org identifier a UUID (WWID-2381) (#51)

### Other
- remove confirmation_renewal confirm modal and status polling


## [1.11.6] - 2026-09-21

### Fixed
- **orgman:** stream bulk upload status via SSE with valid signal refs (#48)


## [1.11.5] - 2026-09-16

### Added
- **ac-callout:** confirmation_renewal confirm modal, live status polling, and docs

### Fixed
- **ac-callout:** bound renewal-order-status polling with a max attempt count

### Maintenance
- **ac-callout:** use wicket-acc theme variables in modal and spinner styles


## [1.11.4] - 2026-09-02

### Fixed
- **orgman:** keep org UUID in group member custom data (#47)


## [1.11.3] - 2026-09-02

### Fixed
- **orgman:** run bulk upload batches as the acting user (#43)


## [1.11.2] - 2026-09-02

### Added
- **admin:** add required account center pages notice (#45)


## [1.11.1] - 2026-09-01

### Fixed
- **orgman:** render contact list link once at organization level (#46)


## [1.11.0] - 2026-08-31

### Fixed
- **orgman:** fail closed when direct removal cannot resolve membership #minor (#39)


## [1.10.1] - 2026-08-26

### Fixed
- **acc:** drop dynamic property self-registration in Notification service (#38)


## [1.10.0] - 2026-08-26

### Fixed
- **orgman:** direct roster removal ends membership, validate membership uuids #minor (#37)


## [1.9.0] - 2026-08-25

### Added
- **org-roster:** shared action labels, nav-style details actions, opt-in single-org landing skip #minor (#36)


## [1.8.9] - 2026-08-21

### Fixed
- **seats:** remove checkout return URL override, purge roster cache (#35)


## [1.8.8] - 2026-08-21

### Added
- **org-roster:** add wicket/org-roster/enabled kill switch filter (#34)

### Documentation
- add PR description template #norelease


## [1.8.7] - 2026-08-17

### Fixed
- **org-management:** stop org_id/org_uuid redirect loop on legacy rosters


## [1.8.6] - 2026-08-13

### Fixed
- **roster:** stop createConnection masking payload-build errors (#30)


## [1.8.5] - 2026-08-13

### Fixed
- **security:** close object injection and output XSS in touchpoint blocks (#31)


## [1.8.4] - 2026-08-11

### Added
- **roster:** make bulk upload strategy-aware (#28)


## [1.8.3] - 2026-08-11

### Fixed
- **mdp:** access WACC MDP service via method call, not property


## [1.8.2] - 2026-08-10

### Added
- **profile-image:** configurable MDP field picker (WWID-1911)
- **exports:** roster download with adaptive sync/async and round-trip columns

### Changed
- **profile-image:** refresh as subtle link with WP spinner (WWID-1911)
- **rest:** rename namespace org-management/v1 -> wicket/orm/v1

### Fixed
- **profile-image:** guard refresh-empty and field drift (WWID-1911)
- **profile-image:** exclude enum fields from MDP field picker (WWID-1911)
- **exports:** show success panel after sync download instead of navigating
- **exports:** modal close on completion + enrich roles/relationship_type columns
- **exports:** correct Datastar signal syntax in roster download modal

### Maintenance
- update dependencies
- update dependencies

### Other
- Revert "refactor(rest): rename namespace org-management/v1 -> wicket/orm/v1"


## [1.8.1] - 2026-08-07

### Fixed
- normalize MDP membership PATCH path with leading slash


## [1.8.0] - 2026-07-31

### Changed
- **rest:** rename org-management/v1 namespace to wicket-acc/v1 #minor


## [1.7.16] - 2026-07-29

### Fixed
- do not require Gravity Forms API directly


## [1.7.15] - 2026-07-28

### Fixed
- **ac-org-profile:** cast hide_alternate_name_field to bool


## [1.7.14] - 2026-07-27

### Fixed
- **roster:** guard contacts search action expression

### Maintenance
- **deps:** bump hyperfields to 1.4.5 + hyperblocks to 1.3.4
- **deps:** directly require jetpack-autoloader + bump hyperfields to 1.4.4
- **deps:** bump hyper* libraries to asset-url-fix releases


## [1.7.13] - 2026-07-27

### Fixed
- **roster:** show delayed membership roster and correct summary block


## [1.7.12] - 2026-07-23

### Added
- **org-roster:** show group desc, back button, observer default role


## [1.7.11] - 2026-07-20

### Added
- refactor org-profile block onto shared widget-profile-org component
- add MDP Widget Config setting to AC individual-profile block

### Fixed
- reject list-shaped JSON as mdp_json_config in both profile blocks
- promote hide_alternate_name_field to typed constructor property
- merge hiddenFields toggle into widget_config instead of overwriting
- restore migrate link for mdp_json_sections on org profile block

### Documentation
- clarify migrate link replaces, not copies, the config key


## [1.7.10] - 2026-07-16

### Fixed
- **roster:** stop assigning default "Main Contact" on add member [WWID-1988]


## [1.7.9] - 2026-07-13

### Fixed
- roster removal first-click failure and add member button styling

### Documentation
- add automated release process to AGENTS.md #norelease
- self-contained release automation reference #norelease
- add release automation reference #norelease


## [1.7.8] - 2026-07-09

### Added
- **ci:** auto version bump, tag, and changelog on merge to main

### Fixed
- **roster:** contacts search spinner and Search/Clear button toggle
- **roster:** contacts search spinner + same-day member removal clamp


# 1.7.7 / 2026-07-08
- Additional seats "Purchase" button now shows by default for authorized users regardless of seat availability. New config `integrations.additional_seats.show_button_when_full_only` (default false) restores the original seats-full-only behaviour.
- Fixed membership owners being denied the purchase button: `can_purchase_seats` now grants the right to the actual membership owner (ownership relationship), including delayed (not-yet-started) memberships. Multi-tier orgs pass the specific membership UUID so the correct tier is evaluated.

# 1.7.1 / 2026-06-25
- Added opt-in multi-tier additional seats flow for orgs holding several active membership tiers at once (e.g. ESCRS). Tier mode activates via `additional_seats.tier_mode` / `tier_skus` config; legacy single-SKU sites are unaffected.
- Tier-specific WooCommerce product resolution per membership tier slug, derived as `{sku_prefix}-{tier-slug}` or mapped explicitly via `tier_skus`.
- Per-line-item MDP-only fulfilment on order completion: bumps the correct `organization_memberships.max_assignments` per line item, with per-item idempotency (`tier_seats_applied`) and partial-fulfilment retry safety (`tier_seats_partial`).
- Gravity Form tier-slug hidden field + per-tier quantity inputs support; form resolved by slug via `wicket_gf_get_form_id_by_slug()`.
- Admin setup-warning card now shows expected form slug and tier-slug field parameter with explanations.
- Fixed partial MDP failure permanently dropping unfulfilled tier items.
- Preserved legacy single-SKU quantity cap of 100 on legacy sites; tier-mode fields honour configured `max_quantity`.

# 1.5.64 / 2024-10-18
- Available classes to hide elements based on existing memberships.
- Avoid loading assets when we are not viewing an ACC related page.
- Helper to load template parts from child theme templates.

# 1.5.32 / 2024-10-15
- Integrated Organization Management pages into ACC. Pages can be controled from the backend, just like any other ACC page.
- Translate "subscription" to "membership" with CSS in ACC membership history table. WPML compatible.

# 1.5.24 / 2024-10-08
- Added code to hide Tax row on cart.
- Fixed WC HPOS compatibility.
- Fixed admin notice when WC is disabled.

# 1.5.10 / 2024-10-02
- Added On-Hold Order Pending Callout

# 1.5.6 / 2024-09-26
- Introducing a local compilation step to have Tailwind CSS structure and layout classes available at the plugin level. There's no need to modify different themes or whitelist Tailwind classes for them to work. This prevents missing Tailwind classes across different Wicket theme versions used in production.
- Added a new WC endpoint to the list of preferred endpoints to be loaded from WC directly, to fix an issue reported by Melissa.
- Fixed an issue with Payment Methods endpoint not working correctly when used with WPML.
- Selective loading of WooCommerce wrapper class, to avoid breaking ACC Dashboard.
- Removed the build step. chef-KISS.

# 1.4.5 / 2024-09-25
- Enforcing PSR-12 and PER standards from [PHP-FIG](https://www.php-fig.org/).
- Fixed an issue with Touchpoint blocks not displaying the correct number of total results.

# 1.3.56 / 2024-09-23
- Add a renewal callout filter for next tier products and debug changes.
- Avoid cache when displaying user's profile picture on Profile Picture Block.
- Touchpoints Blocks (Calendar and MicroSpec) now have a column view configuration. Default 1, to display results as list.
- Remove "order again" button from WooCommerce order history.
- Fixed Welcome Block's Edit Profile button compatibility with WPML. Also, added the (optional) ability to use the auto-mapping on ACC options to avoid having to use manual linking.
- Some WooCommerce endpoints need to be load from WC's own main page. So we are sending the user to those pages from the ACC when needed.
- Fixed loading of WC endpoints on translated pages.

# 1.3.38 / 2024-09-16
- Renewals can use WC subscription now coming from membership plugin callout.
- Because we can't control other plugins doing wrong usage of PHP headers in conjunction with WordPress, we are now checking if headers have been sent before redirecting the user. If they have, we'll use a meta refresh redirect instead. If they have not, the usual wp_safe_redirect() is still in use. Not the most elegant solution, but it works for now, until we can find a better way to do this.

# 1.3.36 / 2024-09-08
- Re-worked the entire ACC "router" logic. Again. Forget about 1.2.x changes. Now it follows a more standard WordPress routing approach, without use of custom rewrite rules or replacing URLs on the fly, introducing less bugs, and preventing conflicts with other plugins, like WPML. Also: it's more efficient. Speedier.
- Fixed several Warnings. Some of them caused Fatal Errors on some site/server configurations.
- No guests on ACC pages.
- Fixed Touchpoint blocks not respecting the number of results per page.
- Fixed WooCommerce endpoint pages not being redirected to the ACC counterparts.
- Added our ACC page template to the page editor, so you can select it as a page template for regular WP pages (for legacy Org Management pages).

# 1.2.20 / 2024-09-04
- Revamped the entire /account-centre/ rewrites from before, that were only hijacking parts of the WooCommerce my-account page. Now the new implementation does not interfere with WordPress rewrite rules. This was causing issues with 3rd party plugins, like WPML, that simply broke because they weren't able to determine the proper URL for a page.
- Fixed WPML compatibility issues with ACC pages.
- Added ACC pages into the default WordPress menu editor.
- Added Shortcuts to the ACC Menu on the backend, for easy access to: Menu Editor, WooCommerce Endpoints. Can be extended with new shortcuts in the future.

# 1.1.56 / 2024-09-02
- Switch display Pending Approval Callout to swap out the Become A Member Callout and remove from Renewal Callout
- Added options to Touchpoints Blocks to show/hide View More Events link and to display an optional Title.
- Removed leftovers from old profile picture implementation.
- Fixed Welcome Block link when using WPML.

# 1.1.50 / 2024-08-29
- Added a new option to change the spelling of Centre/Center in the ACC. Option is linked with previous option available at base theme level. Both read/write to the same DB field.

# 1.1.36 / 2024-08-21
- Fixes an issue where a malformed image could trigger a fatal error on the Picture Profile Change block.
- Fixes ID placement and spacing of items on the Welcome block.

# 1.1.31 / 2024-08-19
- Applied Wicket language style to block: Welcome.
- Fixed and issue where ACC blocks were loading stylings twice. WP already handles styles and scripts inclusion for blocks defined in block.json file.
- Fixed responsive issues on the Welcome block.

# 1.1.20 / 2024-08-16
- Additional info block: Resources overrides can be activated on an annual date range, Org UUIDs can be set dynamically with URL param, can tell AIs to show required star, and Slug Support.
- Fixed an issue for additional ACC pages not loading navigation menu. Pages that aren't default WooCommerce pages, weren't being considered on the previous method of template override. Now, every page inside ACC is considered. A default template is provided for all pages: page-wicket-acc.php
- Added option to set a default profile picture for the user at the ACC options. So sites can have a different default profile picture deppending on their needs.

# 1.1.16 / 2024-08-14
- Added option to hide the "Additional Info" section from the Org Profile block. To be used when the Additional Info block is used by itself with a custom schema.

# 1.1.14 / 2024-08-13
- Fixed an issue where the Touchpoints Events Calendar block wasn't showing events.

## 1.1.13 / 2024-08-07
- Implemented a way to keep but disable any block (for devs). Add an underscore to the block folder name to disable it.
- Fixed an issue related to ACC assuming WPML was always installed and active.

## 1.1.12 / 2024-08-02
- Removed page for Locations, Banners and Subsidiaries from ACC options.
- When saving ACC options, flush rewrite rules once.
- Fixed loading of ACC pages (CPT wicket_acc).
- Improved method to override CPT wicket_acc URLs.
- Fixed WP menu not showing on the ACC pages, because of missing default value for the sidebar location.
- Fixed an issue with the welcome block not showing MDP ID on the front end when the option was enabled.
- Fixed an issue with ACC plugin not overriding the default WP avatar behavior properly.
- Fixed an issue where ACC wasn't using the correct spelling of the ACC, based on the main base plugin option.
- Fixed an issue where the Touchpoints Events Calendar block wasn't showing events.
- Fixed an issue where the Touchpoints Events Calendar block wasn't displaying links for upcoming and past events.
- Fixed an issue where the Touchpoints Events Calendar block wasn't aligning navigation links properly.
- Fixed an issue where the Touchpoints Events Calendar block wasn't properly getting the configured number of results and type of events to display.

## 1.1.6 / 2024-08-01
- New block: Touchpoints MicroSpec. Can also show single event data on a page.
- Added instructions on how to use WACC() helpers, and how to extend it.
- Fixed the exporting of json files from ACF field groups. Caused by a dual issue with the plugin and the docker container and his permissions to write to the file system. New set of json files are now cleanly generated and available for syncing on clients sites via ACF settings.

## 1.1.3 / 2024-07-30
- Proper namespace for the plugin.
- Proper template interception/overriding for child themes.

## 1.1.1 / 2024-07-29
- Added user MDP ID into Welcome Block.
- Tested and released the new WACC() helper function.

## 1.1.0 / 2024-07-26
- New Block: Touchpoints MicroSpec.
- Added functionality to load block templates from child theme to be overridden by theme devs, using same logic as WooCommerce. Copy files from /templates-wicket/ to your theme/child theme /templates-wicket/ folder and edit as needed.
- Added a global WACC() function to access the plugin's functionality, without polluting the global namespace with more helper functions
- Fixed an issue in AC plugin that was improperly doing a https://developer.wordpress.org/reference/functions/flush_rewrite_rules/ on EVERY WP page load.
- Profile Picture Block: Added ability to remove an uploaded image.

## 1.0.22 / 2024-07-22
- New Block: Profile Picture Change.
- Reordered Touchpoints Block.

## 1.0.21 / 2024-07-18
- Add WPML Multilingual Compatibility

## 1.0.16 / 2024-06-26
- Fix: Container and menu style updates

## 1.0.14 / 2024-06-25
- Fix: Expose custom templates

## 1.0.13 / 2024-06-21
- Add: Localization

## 1.0.10 / 2024-06-13
- Add: Membership Plugin Integration

## 1.0.9 / 2024-06-13
- Add: Secondary menu area

## 1.x.x / 2023-09-02
- Forked: Forked plugin for Wicket Account Centre

## 1.3.2 / 2023-09-01
- Fix: Fixed file upload security issue

## 1.3.1 / 2023-08-28
- Fix: Fixed layout issues on frontend

## 1.3.0 / 2023-08-24
- Update: Security update

## 1.2.1 / 2023-08-17
- Fix: Fix typos

## 1.2.0 / 2023-08-16
- Update: Compatible with WooCommerce High-Performance Order Storage (HPOS)
- Update: Compatibility updated for latest versions of WooCommerce and WordPress

## 1.1.4 / 2022-10-24
- Fix: Fixed "Failed Security Check" message issue

## 1.1.3 / 2022-09-21
- Fix: Fixed nonce issues
- Fix: Fixed JS issue in admin panel

## 1.1.2 / 2022-09-21
- Update: Compatibility updated for latest versions of WooCommerce and WordPress

## 1.1.1 / 2020-11-24
- Fix: Backend icons preview issue fixed for windows
- Add: Added shortcode compatibility in text editor

## 1.1.0 / 2020-11-23
- Add: Sorting options for default and new endpoints
- Fix: Compatibility fixes with top themes
- Add: Custom background and text colors for endpoint tabs
- Update: Option to use the theme default my account layout or replace with an attractive yet simple plugin's my account design

## 1.0.0 / 2020-07-27
- Other: Initial release of the plugin
