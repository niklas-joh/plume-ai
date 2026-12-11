## Accessibility Validation Checklist

The Reviewer agent MUST verify all these items before approving an implementation.

### Keyboard Navigation
- [ ] All interactive elements focusable.
- [ ] Tab order logical.
- [ ] Focus visible (outline or equivalent).
- [ ] No keyboard traps.

### Screen Readers
- [ ] Images have alt text.
- [ ] Form inputs have associated labels.
- [ ] ARIA labels where needed.
- [ ] Landmark roles used appropriately.

### Visual
- [ ] Colour contrast meets WCAG AA (4.5:1 text, 3:1 large).
- [ ] Information not conveyed by colour alone.
- [ ] Text resizable to 200% without loss.

### Forms
- [ ] Error messages associated with inputs.
- [ ] Required fields indicated.
- [ ] Instructions provided before form.
