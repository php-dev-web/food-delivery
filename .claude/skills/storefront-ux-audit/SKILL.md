---
name: storefront-ux-audit
description: Review or improve the public cafe storefront in apps/web, including its responsive layout, menu, search, cart, and checkout experience.
---

# Public cafe storefront review

Use this checklist for the tenant-facing storefront in `apps/web`. It supplements `.claude/skills/nuxt-best-practices`; it does not replace the project's Nuxt rules or authorize changes to admin pages, platform screens, or backend behavior.

## Before changing the UI

- Read the relevant Nuxt rule and inspect the current implementation, existing styles, and tenant-specific configuration.
- If a live render is available, inspect the `reference-demo` tenant at desktop and phone widths.
- Treat the user's brief, existing tenant settings, and established project styles as the source of truth. Do not apply demo branding, catalog data, or assets to other tenants.

## Review the experience

- **Hierarchy:** The cafe name, contact details, promotions, category navigation, menu search, and ordering actions are easy to find and read.
- **Catalog:** Category order and product content are coherent; cards keep names, photos, descriptions, weights, badges, prices, discounts, and add controls legible without clipping or inconsistent heights.
- **Search:** Result counts match visible results; empty results, clearing the query, and keyboard use work clearly.
- **Cart and checkout:** Empty and filled states are clear; quantities and totals stay aligned; cart contents survive reloads and remain scoped to the tenant; delivery/pickup requirements and order errors are understandable.
- **Responsive layout:** Check phone and desktop renders, plus tablet when changing a breakpoint. Look for horizontal page overflow, clipped controls, awkward wrapping, sticky-header overlap, and touch targets that are hard to use.
- **Accessibility:** Controls have meaningful names, keyboard focus remains visible, dialogs can be operated and dismissed with the keyboard, contrast is readable, and reduced-motion preferences are respected.

## Make and verify changes

- Fix the highest-impact observed defects using existing Vue/CSS patterns. Preserve the current design system and tenant isolation; avoid adding a component library for a visual-only fix.
- Verify behavior and appearance in the affected viewport(s). Prefer fresh screenshots over old captures. If the app cannot be rendered, state which visual checks remain unverified.
- Run the production build when changes warrant it. Do not add or run tests unless the user asks.
