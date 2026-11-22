# Just One More Thing — User Guide

**Just One More Thing** (`local_jomot`) automatically builds a personalised quiz for each
student when they submit an assignment. The generated quiz uses the **AIText** question type,
which marks and gives feedback on free-text responses.

Each quiz:

- Reflects the individual student's own submission, not a generic template
- Appears automatically after the next cron run — no manual step needed
- Is placed directly below the assignment it comes from, in the same section (newest quiz first)
- Is named `assignmentname (Student Name)` after the student who submitted, e.g. `Essay 1 (Adam Smith)`
- Can only be seen and taken by the student it is named after (hidden from everyone else)
- Is replaced when the student submits again, so it reflects their latest work. If the student
  has already attempted the old quiz, it is kept (with its grade) and the new quiz is added

## Requirements

- Moodle 5.0 or later
- The **AIText** question type (`qtype_aitext`) installed
- The **AI Content Manager** plugin ([`local_ai_content`](https://github.com/bycs-lp/moodle-local_ai_content))
  installed, for extracting text from submitted files
- An AI provider for question generation, picked in the plugin's **AI backend** setting: a provider
  enabled in Moodle's core AI subsystem (**Site administration → AI**), or the AI manager
  (`local_ai_manager`) if installed. The AI bridge tool (`tool_ai_bridge`) is used when installed but
  is optional.
- The plugin installed by an admin (**Site administration → Notifications**)

## Enabling it on an assignment

1. Open any assignment and choose **Edit settings**.
2. Scroll to the **Just One More Thing** section near the bottom of the form.
3. Tick **Generate quiz from assignment**.
4. Save the form.

![Enabling quiz generation in the assignment settings form](jmot_form.png)

The help icon next to the checkbox explains: *"When enabled, Just One More Thing will
automatically generate a quiz based on this assignment's content after submission."*

## What happens next

When a student submits the assignment, the plugin queues a background task. On the next cron
run that task sends the student's submission to the AI, generates the questions, and creates
the quiz in the course — named after the student, and restricted so only that student can
access it.

## What kind of submissions are handled

The plugin reads two kinds of submission content and combines them into the text sent to the AI:

- **Online text** — the content a student types into the in-browser text editor. HTML formatting
  is stripped, so the AI receives plain text (headings, bold, lists, links and similar markup are
  removed; the words remain).
- **Attached files** — text is extracted by the **AI Content Manager** plugin (`local_ai_content`).
  Plain-text files (`.txt`, `.csv`, `.md` and similar) are read directly; word-processor documents
  (such as DOCX or ODT) are converted to text using your site's document converter. **PDFs and
  images** are also read when AI Content Manager is set to use the AI Manager (`local_ai_manager`)
  backend with image-to-text available. The extracted text is included alongside the online text.

When both online text and files are present, the content is labelled (`[Online text submission]`
and `[Submitted files]`) so the AI can tell the sources apart. Extracted file text is cached by AI
Content Manager, so a student resubmitting the **same** file is not extracted again.

The following are **not** read and have no effect on the generated questions:

- **Audio and video**, and images embedded in the online text.
- **Files AI Content Manager does not support**, files with no text, and files whose extraction
  fails — these are skipped and noted in the cron log. The names of skipped files are also included
  as a short note in the text sent to the AI, so the generated questions reflect that some submitted
  content was not analysed.

Notes:

- Document conversion depends on a working site **document converter** (for example unoconv or a
  Google Drive converter) being configured by an admin. Without one, only plain-text files, online
  text and (with a suitable AI backend) PDFs and images are used.
- PDF and image extraction sends the student's file to the configured AI service and counts
  against the submitting student's AI quota.
- Supported file types for the current site configuration can be checked on AI Content Manager's
  **Test text extraction** admin page.
- If a submission has **no** usable text at all (no online text and no convertible files), the quiz
  is still created but contains **no AI-generated questions**.

## Options

When editing the assignment you can also control:

- **Number of questions** — how many questions the generated quiz contains (default 5,
  maximum 50). Questions are shown one per page.
- **Quiz visible to students** — make the quiz visible immediately, or leave it hidden
  (the default) so you can review it before releasing.
- **Additional AI prompt** — extra instructions added after the default prompt, to steer how the
  AI generates questions for this assignment.
- **Template quiz** — pick an existing quiz in the course whose settings (time limit, attempts,
  grade method, review options, etc.) are copied into each generated quiz. Any questions in the
  template quiz are also copied into each generated quiz, keeping their order and marks; the
  AI-generated questions for the student's submission are added after them. Per-student naming,
  visibility and access are still controlled by the plugin. Choose *Default settings (no
  template)* to use the plugin defaults.
- **Marks per question** — the maximum mark for each AI-generated question (default 1). Questions
  copied from a template quiz keep the marks they have in the template.
- **Maximum quiz grade** — the maximum grade for the generated quiz; the total of the question
  marks is scaled to it. Leave empty to use the template quiz grade, or 10 when there is no
  template.

## Admin settings

Under **Site administration → Plugins → Local plugins → Just One More Thing**:

- **Default AI prompt** — the task description sent to the AI when generating questions: what
  kind of questions to write and what the grading instructions for each should contain.
- **Output format prompt** — instructions telling the AI to reply with JSON. They are added at the
  end of the prompt, after the student's submission. Change them with care: the reply must still be
  a JSON array of objects with `questiontext` and `aiprompt` keys, or no questions can be created.

Both prompts accept the `{numquestions}` placeholder, which is replaced with the assignment's
number of questions. Leave a prompt empty to use the built-in default. Edit them to experiment
with the wording sent to the AI.

- **AI backend** — which AI system generates the questions: Moodle's core AI subsystem (default),
  or the AI manager (`local_ai_manager`) when it is installed.
- **Template tag** — when set, only quizzes whose activity carries that tag appear in the
  **Template quiz** selector. Leave empty to list every quiz in the course.

## License

GNU GPL v3 or later — see <http://www.gnu.org/copyleft/gpl.html>

## Author

Marcus Green, 2026
