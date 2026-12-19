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
| `prose-create-article.txt` | 220 words (about 212 of them prose), a Markdown heading, five paragraphs: a post written as chat text. |
| `prose-conversational-200.txt` | 200 words, no heading, two paragraphs: a conversational answer that must not be staged. |
| `prose-update-rewrite.txt` | A rewrite of an existing post's introduction, as prose. |

## Measured replies (`measured-*.txt`)

Real assistant replies from Claude Sonnet 4.6, recorded on 19 December 2026 on a WordPress install
with forced tool use switched off, each in a new conversation. They were used to set the thresholds
in `ProseDraft` (#1604). The model's own text is kept as it was, apart from redactions: the site
title became "Example Blog", the post title and ID in the review reply became "Example Post Title"
and 123, and no person's name appears. Topic suggestions refer to a public blog subject only.

| File | What it is | Prose words (paragraphs of 15+ words) | Article shaped |
|---|---|---|---|
| `measured-post-en-short.txt` | A real post, English | 382 (9) | yes |
| `measured-post-de-short.txt` | A real post, German | 313 (8) | yes |
| `measured-create-topic-ideas.txt` | Topic ideas after "Help me write a new blog post. What topic should we start with?" | about 74 (3) | no |
| `measured-create-topic-ideas-de.txt` | The same question in German | 80 (3) | no |
| `measured-create-topic-ideas-sv.txt` | The same question in Swedish | 72 (2) | no |
| `measured-create-clarifying-questions.txt` | Clarifying questions after a request for a post | 53 (1) | no |
| `measured-explanation-de.txt` | An explanation of caching, German, no post requested | 306 (9) | yes, by shape; the intent test keeps it out |
| `measured-update-review-analysis.txt` | A readability review of an existing post | 488 (10) | yes, by shape; the intent test keeps it out |
| `measured-loose-list.txt` | Authored, not recorded: numbered ideas with a blank line and an indented description under each | low | no |

Prose words are words on lines that are not a heading, list item (or its indented continuation),
table row, rule, blockquote or code. One model and a handful of replies: these figures are
evidence for the chosen thresholds, not proof for every model.
