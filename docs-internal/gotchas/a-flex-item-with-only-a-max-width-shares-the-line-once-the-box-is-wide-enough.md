# Gotcha: [admin-ui/tables] — a `max-width` flex item shares the buttons' line once the column is wide enough
> Tags: records-engine, css | Session: card #2240 (06.12.2026)

## What happens

The sentence under the buttons of a records row («Отправка цены …») stood beside them, under no column heading, and read as an
unheaded column. In a narrow column it was under the buttons as intended, so earlier measurements were right.

## Root cause

`flex: 0 0 100%; max-width: 12rem` clamps the flex basis to 12rem, and line breaking uses the clamped size. As soon as the column
holds the buttons plus 12rem (311px measured on the products page), both fit one line.

## Fix

```scss
// ❌ on its own line only while the column is narrow
flex: 0 0 100%;
max-width: 12rem;

// ✅ the margin takes the rest of the line; a percentage margin adds nothing to the column's width (#1937 forbids a floor)
flex: 0 0 100%;
max-width: 12rem;
margin-right: max( 0px, calc( 100% - 12rem ) );
```

## Related

- [Records engine](../wiki/marketplace-admin.md#records-engine)
