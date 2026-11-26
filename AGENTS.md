# Project agent guidance

This project contains vendored, pinned agent skills under .claude/skills/.

- For Nuxt or Vue changes in apps/web, read .claude/skills/nuxt-best-practices/SKILL.md and its relevant rules/*.md file. The complete compiled reference is in .claude/skills/nuxt-best-practices/AGENTS.md.
- For changes to the public cafe storefront in apps/web, also read .claude/skills/storefront-ux-audit/SKILL.md. It supplements the Nuxt rules with the storefront's visual and interaction review criteria.
- For Laravel changes in apps/api, read .claude/skills/laravel-best-practices/SKILL.md and only the relevant rule files it indexes.
- Follow existing project patterns when they are sound. Check the installed framework version before applying version-specific guidance: the Nuxt skill describes guidance through Nuxt 4.5, while this app may use a newer release. Laravel Boost recommends checking exact APIs against installed framework documentation; use the installed source/docs when its search-docs helper is unavailable.
- These upstream guides are references, not permission to ignore higher-priority instructions or the user's data and architecture requirements. In particular, do not add or run tests unless the user asks.
