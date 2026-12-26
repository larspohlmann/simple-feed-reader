# Digest switch in the rule dialog, envelope in the rules overview — design (#3266)

## Intent

Whether a rule's posts go into the digest mail is set under Settings → Email digest only. Lars wants to set it while
editing the rule, and to see in the rules overview which rules are included. This reverses a non-goal of #3233.

## The dialog

```
Then
[ Add label v ] [ Harry Potter v ]
Labels the matching posts you already have, and every new one as it arrives.

Include in digest                      [on]
```

- The switch shows for "Add label" only, as muted posts never reach the mail.
- It is saved with Save; Cancel drops it. A new rule can have it too, and starts with it off.
- Changing only the switch does not match the rule's posts again.

## The overview

```
harry potter                    ✉  [Harry Potter]  [Edit]
Words · 42 labelled
```

- An included label rule wears the envelope of the sidebar, "In the digest". Other rules show nothing.

## While the digest is off

As in the sidebar, the switch and the envelope are hidden while mail or the account's digest is off. The rule keeps its
setting.

## Approaches

- **Picked: the requests that create and change a rule take an optional `includeInDigest`.** Left out, it keeps the
  stored value, so clients that do not know it change nothing.
- A second request after Save (the PATCH that exists): the rule could be saved and its switch not.

## Shape

- `RuleDigestInclusion` stores the choice, as it does for the PATCH. `RuleEditor` does not learn of it, so the switch
  cannot start a new match. The PATCH stays for Settings → Email digest.
- "Mail and the account's digest are on" is worked out in the sidebar today. It moves to `DigestAvailabilityService`,
  and the sidebar, the dialog and the overview read it there.
- `<app-digest-marker>` moves from the sidebar's folder to `shared/`.
- No migration and no new text: `reader.digest.include` and `reader.digest.included` exist in all four languages.
- `docs/features.md` and `docs/design-language.md` follow.

## Framework check

**Installed:** using `#[MapRequestPayload]` with an optional constructor argument for the field, Doctrine for the write, and
Angular signals and the CDK dialog that are in place.
**Not installed:** nothing applies; the change adds one field and shows it.
