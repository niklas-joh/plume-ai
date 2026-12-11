## Performance Validation Checklist

The Reviewer agent MUST verify all these items before approving an implementation.

### Assets
- [ ] CSS enqueued via `wp_enqueue_style()` not inline.
- [ ] JS enqueued via `wp_enqueue_scripts()` not inline.
- [ ] Scripts loaded in footer where possible (`in_footer`: true).
- [ ] No render-blocking resources on front-end.

### Database
- [ ] No N+1 query patterns.
- [ ] Expensive queries cached with transients.
- [ ] Autoload set to 'no' for large options.
- [ ] Custom queries use indexes.

### Images
- [ ] Lazy loading enabled.
- [ ] Responsive sizes provided.
- [ ] WebP format where supported.

### Caching
- [ ] Plugin works with object cache.
- [ ] No cache-breaking on every request.
- [ ] Proper cache invalidation on updates.
