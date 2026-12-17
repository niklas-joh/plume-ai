# Chat terminal guard fixtures

Plain text inputs for `PlanGuardTest`, `ProseDraftTest`, `TerminalGuardTest`,
`ChatRestControllerTerminalGuardTest` and the plain PHP verifier. Every file is data: read it, never
run it. A trailing newline is trimmed by the tests.

## Copied as data from the GitHub issues (names redacted)

| File | Source |
|---|---|
| `text-claims-staged.txt` | The reply recorded in #1132, step 3 ("I've submitted the update plan for post 224 ..."), with the post title and the user's name left out. |
| `text-topic-question.txt` | The topic question from the review chip prompt in #1132. |

The user phrasings of #1132 (the four steps and the two chip prompts) and the "Would you like me to
update the post?" friction in #765 are inputs to `PlanGuard::intent()`, held inline in
`PlanGuardTest`. No line in either issue read as an instruction to an assistant, so none was left out.
The nightly triage comment on #1132 was not used.

## Authored for this slice (no recording could be used as is)

| File | Purpose |
|---|---|
| `text-update-plan-in-prose.txt` | A plan written as prose that also claims it was submitted. |
| `text-review-panel-claim.txt` | A claim built on the review panel being open. |
| `chat-response-claims-staged.txt` | A claim as it would arrive through `chat_response`. |
| `text-offer-update.txt` | The weaker claim that counts only when the user asked for a plan. |
| `text-clarifying-question.txt` | A question that makes no claim. |
| `negative-01.txt` to `negative-10.txt` | The ten sentences that must never count as a claim (from the #1132 plan). |
| `prose-create-article.txt` | 220 words, a Markdown heading, five paragraphs: a post written as chat text. |
| `prose-conversational-200.txt` | 200 words, no heading, two paragraphs: a conversational answer that must not be staged. |
| `prose-update-rewrite.txt` | A rewrite of an existing post's introduction, as prose. |
