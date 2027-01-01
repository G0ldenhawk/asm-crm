# Native stage robots

Open **Роботы** in a pipeline column header. The editor requires global lead visibility and pipeline-edit permission. New definitions default to enabled on save; the owner can explicitly clear the checkbox. Enabling observes future qualifying events, not historical backfill. Existing fixed reminder chains remain active and are labelled separately; adding a robot does not silently replace them.

## Rule

Choose stage entry, inbound client message, an agreed appointment, or an exact calendar date. Delay is in minutes; calendar and daily clocks use Asia/Almaty. Appointment triggers are relative to the signed native appointment, not arbitrary activity guesses. Choose text, private file (up to 10 MB), manager task, or a same-pipeline stage transition. Supported substitutions: `{name}`, `{lead}`, `{stage}`, `{appointment_date}`. Optional manager condition and cancellation after a new reply apply per rule. Lower priority number runs first at the same due time.

## Execution

`NativeFlowTick` calls `NativeStageRobots` in the existing native minute scheduler. No agent/host timer is involved. Stage snapshots track re-entry epochs; rule revisions and event identities deduplicate runs. Old historical events are not backfilled. Edits/disable cancel waiting runs; already submitted sends retain their provider fence. Stage, manual-touch and appointment revisions are checked immediately before action. Stage cycles and automatic transitions into appointment, no-show or qualified negotiation states are rejected.

The shared `NativeFlowOutbound` identity lock, personal STOP, unresolved-send fence, duplicate guard and exact provider-receipt reconciliation are reused. Unknown outcomes are not automatically resent. No outgoing message is considered complete merely because an HTTP call returned. Waiting work older than one day expires for explicit review.

## Storage and deployment

Tables: `aidos_stage_robots`, `aidos_robot_contacts`, `aidos_robot_runs`. Files are private under `storage/app/private/native-robot-files`, content-hashed and served only through the authorized controller. Upload limits are 10 MB / 12 MB HTTP envelope.

Deployment source of truth is the read-only native-flow overlay recorded in `compose.override.yaml`; keep its mapped sources together. Rebinding an atomically replaced file requires recreating only the app container with the existing image. Source pins, minimal preimages, migration receipt and regressions live in the owner repair task folder. Do not replay migrations, release a personal guard, or recreate previously confirmed sends during recovery.

## Individual deadlines and cancellation

The deal card lists waiting native chain/appointment and custom robot work. Each item has an Almaty datetime editor backed by NativeFlowDueEdit, with authorization, original-deadline compare-and-swap and the same contact fence used by dispatch. Postponement changes the deadline only. A message-driven stage transition follows its confirmed send at the new deadline. Claimed, sent or uncertain actions cannot be rearmed. Edited meeting reminders use absolute meeting date/time in their text.

Manual stage/pipeline changes cancel the prior pending jobs and custom runs before new-stage work is generated. Meeting agreement supersedes pending prospecting and obsolete no-show invitations. Sent/uncertain history remains; a newly generated no-show invitation is not accidentally cancelled.

WhatsApp historical LID and canonical PN conversations can coexist. The authenticated provider webhook selects the native-controlled conversation only when the verified phone, person and lead agree; both histories remain. Do not merge or drop the existing identity/uncertainty guards.
