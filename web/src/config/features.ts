/**
 * Reversible gate for homeowner live-control UX in the web SPA.
 *
 * When false (default): `/levels`, `/presets`, `/settings`, `/claim`, and `/share`
 * show a “moved to iPhone app” notice instead of control UI. Admin/management
 * routes stay available. Flip to `true` to restore the previous homeowner web surface.
 */
export const HOMEOWNER_WEB_CONTROL = false
