## Security Validation Checklist

The Reviewer agent MUST verify all these items before approving an implementation.

### Input Handling
- [ ] All `$_GET` data sanitized before use.
- [ ] All `$_POST` data sanitized before use.
- [ ] All `$_REQUEST` data sanitized before use.
- [ ] Database queries use `$wpdb->prepare()`.
- [ ] File uploads validated (type, size, content).

### Output Handling
- [ ] All dynamic HTML attributes use `esc_attr()`.
- [ ] All dynamic text content uses `esc_html()`.
- [ ] All URLs use `esc_url()`.
- [ ] All JavaScript data uses `wp_json_encode()` or `esc_js()`.
- [ ] `wp_kses()` used only where HTML MUST be preserved.

### Authentication & Authorization
- [ ] Forms include `wp_nonce_field()`.
- [ ] Form handlers verify nonce with `wp_verify_nonce()`.
- [ ] Capability checks with `current_user_can()`.
- [ ] AJAX handlers check nonce AND capability.

### Data Storage
- [ ] Options API used for settings (not direct DB).
- [ ] Transients used for cached data.
- [ ] Custom tables created only when absolutely necessary.
- [ ] `uninstall.php` cleans up all data.
