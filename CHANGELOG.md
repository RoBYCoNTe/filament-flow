# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.17.0] - 2026-12-17

### Added
- `Contracts\ProvidesRequestScopeDependents`: a host may open, with the fields the requester picked, the ones a
  change of them brings into view (a field shown only while a toggle is off). The resolver adds them within what the
  request allows; the history keeps the pick as it was made. See
  [Fields a change brings into view](docs/workflows/request-scope.md#fields-a-change-brings-into-view).

## [0.16.0] - 2026-12-16

### Added
- `OwnerColumn::withRoles(false)`: the owner without the roles under the name, for a host whose records are all
  held by people of the same role.

### Changed
- The owner column centres the avatar on the lines beside it: with the name alone it no longer sits above the
  middle of the avatar.

## [0.15.0] - 2026-12-16

A workflow declared in code can now say who may walk each transition and what its dialog asks for, including
the people a move assigns the record to. The engine always supported both; the Definition SDK could not express
them, and applying a definition wiped the fields it did not know of. Workflows that use neither are unchanged:
their plan stays empty.

### Added
- `Transition::permission()` / `permissions()` with `TransitionPermission::roles(...)`, `::assigned()` and
  `->requireAll()`: who may walk one transition, written to `workflow_transition_permissions`, the table the
  run time already reads. See [Transition permissions](docs/workflows/definition-sdk.md#transition-permissions).
- `Transition::field()` / `fields()` with `TransitionField`: a value the dialog asks for, its control and where
  it goes — `ignored()` (the default), `mapTo()`, `mapToRelationship()`, `mapUsing()` or `assigns()`
  (`TransitionField::assignee()` assigns the record to the chosen users). See
  [Transition fields](docs/workflows/definition-sdk.md#transition-fields).
- `TransitionFormFields`: the rows of the dialog of a transition, shared by the applier and the planner.
- The revision snapshot keeps the fields and the permissions of the transitions too
  (`transition_fields`, `transition_permissions`).

### Changed
- The permissions and the fields of a transition belong to its definition, as its side effects and rules do:
  applying a definition rewrites them. A permission added by hand to a transition of a workflow declared in code
  is removed by the next apply.
- The planner compares the dialog and the permissions of a transition with the declaration: a transition whose
  stored fields or permissions differ (rows written by hand, or by an applier older than the rows it would write
  today) is planned as `updated_transition` (Safe), and the next apply writes it again. A workflow that uses
  neither, and was written by the applier, plans no change.

### Fixed
- `ValidationRule::fromArray()` kept an absent message as an empty one, and a rule read back from an export
  failed with an empty error instead of the default message.
- `WorkflowDefinition::fromArray()` dropped the `validation_level` of the transitions: a transition without
  validation came back validating everything.

## [0.14.0] - 2026-12-05

### Changed
- A list reads the states, the transitions, their permissions and the transitions out of a state once per
  request instead of once per row, through the scoped `Memo`. The entries are emptied when the model they
  depend on is saved, deleted or restored, so a change made in the same request is seen at once.
- The questions about who holds a record (`isAssignedTo()`, `hasAccessOverride()`, `hasAccessDenial()`,
  `getAssignmentTypesForUser()`) are answered from one read of the record's assignments per request. The
  commands that write in bulk (`unassignFrom()`, `reassign()`, `syncAssignments()`, `clearAssignments()`,
  `updateAccessOverrides()`) forget it, and so does the removal in `AssignmentManager`.
- `filament-flow.memo.enabled` set to `false` turns all of this off.

### Deprecated
- `WorkflowStateMemoryCache`: a static array that was never emptied; use `Support\Memo`.

## [0.13.0] - 2026-11-30

### Added
- `Transition::withoutSnapshots()` (and `keepsSnapshots()`): the history of that transition keeps its row
  and its field changes, but not the «before» and «after» snapshots of the record — for a move that runs
  often and stays where it is, such as saving a draft. Stored as `metadata.snapshots = false`; every other
  transition keeps its snapshots as before. See [configuration](docs/reference/configuration.md).

## [0.12.0] - 2026-11-30

### Added
- `refreshTransitionSnapshot()`: takes the «after» snapshot of the last transition again from the record
  as it is now, for a host that writes the values of the move after the transition. See
  [configuration](docs/reference/configuration.md).

### Fixed
- The «after» snapshot of a transition (and of an in-state action) is taken again once the side effects
  have run: it used to miss what they wrote.
- The «before» snapshot uses the values handed over with `withFieldValuesBefore()` instead of the ones the
  host had already saved.

## [0.11.0] - 2026-11-30

### Changed
- A transition whose history cannot be written (the row, its metadata or its snapshots) fails with a
  `TransitionHistoryFailedException` instead of being reported and carried out with no trace; the record
  stays where it was. See [A Move Without History](docs/workflows/database-driven.md#a-move-without-history).
- A Spatie transition and its history run in one transaction, and so do the data, the history and the
  side effects of an in-state action: a failure leaves nothing of the move behind (an in-state action whose
  required side effect fails is taken back too).

## [0.10.0] - 2026-11-29

### Added
- Required side effects: a custom class that implements the new marker interface `RequiredSideEffect` fails
  the transition when it fails, with a `SideEffectFailedException` (the failure of the effect is its previous
  exception), and the record stays where it was — state, history and the effects already applied are taken
  back with the transaction. The built-in `create_child_application` is required too. A host that extends
  `SideEffectExecutor` decides for its own types in `isRequired()`. See
  [Required Side Effects](docs/workflows/side-effects.md#required-side-effects).

### Changed
- A required side effect that fails is no longer reported and skipped: the transition fails. Every other
  effect behaves as before (reported, and the next one runs).
- When a database transition reached through the fallback of a Spatie transition is refused
  (`SideEffectFailedException`, `StaleStateException`), that refusal is thrown, not the exception of Spatie.

## [0.9.1] - 2026-11-29

### Fixed
- A copy of a record read before another move can no longer move it again: a database-only state is
  written only where it is still the one the copy read (`UPDATE … WHERE state = <read>`), otherwise the
  move is refused with the new `StaleStateException`. Two requests that moved the same record at once
  (a double click, two operators) used to run the move — and its side effects — twice. See
  [Two Copies of the Same Record](docs/workflows/database-driven.md#two-copies-of-the-same-record).
- A database transition runs in one transaction: a move refused at the last step leaves nothing behind,
  not even the transition data it had already saved.
- After a database-only move the record remembers the new state as the stored one, so a second move of
  the same instance starts from it.

## [0.9.0] - 2026-11-28

### Added
- The dates the package writes out follow the display timezone of Filament (`FilamentTimezone::set()`), as
  the columns and the fields of Filament do: the timeline of the transitions, the open requests, the recap
  of the exchanges, the annotations, the summary of the assignments and the history of the holders. A host
  that sets nothing reads them in the timezone of the application, exactly as before. There is no new
  configuration key. See [Dates and timezones](docs/guide/installation.md#dates-and-timezones).
- The days left before the term of a request (`OpenRequest::daysRemaining()`) and the "same day" of a
  scheduled check (`date_offset` with the `=` operator) are counted on the calendar of the display timezone.
  A day with no time — a `date` column, a text like `2026-12-31` — starts at the local midnight; a moment
  (a `datetime` column, a text that carries its timezone) stays a moment.

### Changed
- `OpenRequest::toArray()` writes `deadline`, `requested_at` and `answered_at` in ISO 8601 with their
  timezone (`2026-12-31T18:00:00+00:00`) instead of `2026-12-31 18:00:00`. Read back with Carbon they are
  the same moment; code that compares them as text has to be updated.
- `OpenRequest::parseDate()` reads a text with no timezone in the display timezone of Filament — it is the
  hour on the wall of who wrote it — and returns the moment in UTC. A text that carries its timezone is
  taken as written. Nothing changes for a host that sets no display timezone.

### Fixed
- `OpenRequest::daysRemaining()` moved the term of the request to midnight, and the moment it was handed
  too: after the call, a request due at six in the evening read as overdue from the start of the day. It
  now works on copies.


## [0.8.2] - 2026-11-25

### Fixed
- A scheduled check ran over every record in the state it names, whatever call (tenant) the record belongs to.
  On a platform with several calls whose workflows share a state name, the check of one call fired for the
  records of the others: they were told twice, and by a workflow that was not theirs. A check now runs only
  over the records whose workflow is the one it was declared on — the workflow that applies to a record is
  worked out as the engine works it out everywhere else (`Workflow::findForModel()` with the tenant of the
  record).

## [0.8.1] - 2026-11-25

### Fixed
- The scheduled checks stopped at the first record of a host whose keys are not numbers (an ULID, a UUID):
  `WorkflowScheduledCheck::hasAlreadyExecutedFor()` took the key as an `int`, so `workflow:process-schedules`
  failed with «Argument #2 ($modelId) must be of type int, string given» every time it was scheduled, and no
  check ever ran. The key may be a number or a string; the log already kept it as text.

## [0.8.0] - 2026-11-25

### Added
- `Memo`: what a request has already worked out is kept for the rest of the request. An entry says what
  it depends on — the models whose change through Eloquent makes it stale, or an owner object it lives
  with — so nothing is kept without a way to be forgotten. It is a service of the container that is
  forgotten at the end of a request or of a job, it is not a cache, and `filament-flow.memo.enabled`
  turns it off. Hosts can use it for what they ask over and over while a form is drawn.

### Changed
- The permissions service uses it: the workflow a record follows, the state it is in and the rules of
  that state are worked out once per request — and dropped when a workflow, a state, a rule or a role
  override changes through Eloquent — instead of once per field. The roles of the person and the scope
  of the open requests, which Eloquent cannot see changing, are kept for the life of the service, as in
  0.7.1. The answers do not change.

## [0.7.2] - 2026-11-25

### Fixed
- The validation rules of a transition came back in the order the database kept the rows, which is not
  the order they were declared in and changes as rows are updated: the fields a transition asks for
  could appear in a different order from one request to the next. They now come back by `sort_order`
  — the order they were declared in — and by `id` when two share it.

## [0.7.1] - 2026-11-25

### Changed
- Reading the field permissions of a form no longer costs queries a field. A form asks the permission
  of every field it draws, and each question began by reading the state of the record, the roles of the
  person on it (their assignments among them) and the scope of its open requests again: on a form of
  three hundred components, about two hundred and fifty queries a request, each a round trip to a
  database that is often on another machine. The service now works these out once for the life of the
  instance — one reading of a form — and a service asked for again starts empty, so an assignment made
  in between is seen. The answers do not change.

## [0.7.0] - 2026-11-25

### Added
- `TransferTargetResolver`: a record can be handed to a person the panel does not list yet. The
  host names a resolver in `state_access.transfer_target_resolver`; the transfer form then offers
  «an existing person» or the choice the resolver labels, shows the fields the resolver declares,
  and the resolver finds or creates the person and answers with a `TransferTarget`. Finding the
  person and handing the record over are one transaction. Without a resolver the form is the one
  it always was.
- `OwnershipTransfer::transfer()` takes `metadata`, kept in `workflow_owner_changes.metadata` and
  carried by `WorkflowOwnerChanged::$metadata` (empty by default, so nothing changes for callers).
- `AccessControlGate`: who manages the access of a record (the assignment panel and the access
  control dialog) is now a rule of the host, not a boolean. The panel takes a `gate` (the class of
  an implementation), the action takes `->gate()`, and `state_access.access_control_gate` sets
  one for the whole application. The gate is built again on every request, with the person and
  the record of the moment, so the commands of the panel obey it as well as its buttons.
  `AdminAccessGate` (the historical rule) and `SuperAdminAccessGate` (behind `superAdminOnly`)
  are shipped. Nothing changes for whoever names no gate; `superAdminOnly` stays as strict as it
  asked, whatever the configuration opens.

## [0.6.0] - 2026-11-23

### Fixed
- The notifications of a transition were picked by the state it leaves alone: the first transition
  out of that state won, and its notifications were sent for every other act leaving the same
  state, while the ones declared on those acts were never sent. A workflow where one state has
  several exits told the wrong thing (an «advance paid» message on a request for more
  documents) or nothing at all. The transition is now the one that joins the state it leaves and
  the state it reaches, and the notifications sent are the ones declared on it.

### Changed
- When the states of a transition are not known to the workflow, or no transition joins them,
  `findTransitionNotifications()` returns nothing. It used to fall back to every `on_transition`
  notification of the workflow, which sent messages that belonged to no act. Hosts that relied on
  that fallback must declare the notification on the transition it is meant for. This is why the
  release is a minor one: the notifications a host receives can change.

## [0.5.6] - 2026-11-10

### Fixed
- The plan of a workflow no longer reports a transition as changed after every apply when it has
  several rules or effects on the same field. They were read without an order, so PostgreSQL
  answered in the physical order of the rows, which moves whenever space is reused, and the
  comparison — where the order is all that tells such rows apart — failed at random. They are now
  read by `sort_order` and `id`, and so are the role overrides of a state field. As a consequence,
  swapping two checks of the same field is now reported as a change, which it is.

## [0.5.5] - 2026-10-21

### Changed
- The Italian help of the assignment (`help_select_user`, `help_override_view`) says «istanza»
  where it said «domanda»: the host names what it assigns by that word.

## [0.5.4] - 2026-10-21

### Added
- `annotateTransition($key, $label, $value, $at)`: leaves a labelled value on the row of history
  the last transition wrote — a protocol number, a reference. The history is logged before the side
  effects run, so this is what a side effect calls. The value carries its own label and, when
  given, its date; annotating a key again replaces it.
- `WorkflowStateTransition::annotations()` reads them back, and `OpenRequest` carries those of the
  transition that opened the request (`annotations`) and of the one that answered it
  (`answerAnnotations`).
- The open requests, the recap of the exchanges and the timeline draw the annotations beside who
  did the act and when (`partials/annotations`).

## [0.5.3] - 2026-10-20

### Added
- `OpenRequestsEntry::withoutRecap()`: leaves out the folded recap of the earlier exchanges, for a host
  that already draws them somewhere else (the timeline of the record).

## [0.5.2] - 2026-10-19

### Added
- `OpenRequestsEntry::emptyMessage()`: the line that says there is nothing pending, drawn under
  the title while no request is open (`showsEmptyMessage()` tells when it is due). Without it the
  entry stays silent, as before.

### Changed
- The recap of the exchanges is no longer a card of its own: it opens as a line under the open
  requests, in the same block, with a clearer title ("Storico delle richieste e delle risposte").

## [0.5.1] - 2026-10-19

### Changed
- The Italian texts of the ownership of an application (panel, explanation, transfer and its
  history) use the vocabulary of the administration: *titolarità*, *trasferimento*, *titolare*,
  *consultazione*, *collaborazione*. The keys are the same: hosts that overrode them can drop
  the override.

## [0.5.0] - 2026-10-13

### Added
- `StateBulkActionGroup::forDatabaseRecord()` takes an optional `$only`: the names of the
  transitions worth doing in bulk (`null` offers every one, as before; `[]` none).
- The text `filament-flow.bulk_action.not_available` (English and Italian), for a record the user
  cannot take a transition on.

### Changed
- `StateBulkActionGroup::forDatabaseRecord()`: transitions that read the same to the user (same
  label, same target state) are one action instead of a duplicate each, and each record takes the
  one that `getAvailableTransitions()` offers to the current user. A record in a state the action
  does not apply to is skipped; one that applies by state but is not available to the user (access
  rules, actor, guards) is reported. The docblock no longer promises that a no-op action is hidden:
  a bulk action cannot be hidden record by record.

### Fixed
- The planner now sees a change of the `metadata` of a state (`DiffsWorkflowDefinition::stateChanged`):
  before, a changed value was never applied to a workflow already in the database.

## [0.4.2] - 2026-10-10

### Added
- **`Contracts\NarrowsFieldPermissions`**, optional. The permissions of a state are the same for
  every record in it, so they cannot say that a field is out of the picture because of what
  another field holds. A host that binds the contract is asked once per validation pass, with the
  values the pass runs on, and hands back the permissions with those fields marked
  `visible => false`: they are then neither required nor validated, whichever source the rule
  comes from. It can only take away — a field the state hides stays hidden. Without a binding
  nothing changes.

### Changed
- A validation rule on a path that has no permission of its own now follows the closest one above
  it: the columns of a hidden list and the documents of a hidden set are skipped with it, as the
  field itself is. A path with a rule of its own keeps it, so a path made visible again under a
  hidden one stays visible.

## [0.4.1] - 2026-10-09

Supersedes 0.4.0, which is withdrawn: same code, with the wording of the request scope made
abstract. Use 0.4.1.

### Added
- **Request scope** (introduced with 0.4.0). The side that opens a request can pick the fields the
  other side may change and attach documents (`Transition::withRequestScope()`). While the request
  is open the permissions follow the pick, the answer can be refused until a picked field has
  changed (`requireChange()`), and the dialog gains an optional field picker and document upload.
  The pick is recorded in the history with a snapshot: nothing new is stored. The details are in
  the 0.4.0 entry below and in `docs/workflows/request-scope.md`.

### Changed
- The messages, the documentation and the changelog name a **requester** and a **respondent**
  instead of an office and an applicant: the engine does not know who they are in a given flow.
  The labels of the upload (`Documents attached to the request`) and the hints of the request
  (`request_scope_*`, `open_requests_office_hint`) read the same way.

## [0.4.0] - 2026-10-09

### Added
- **Request scope.** The side that opens a request can pick the fields the other side may
  change and attach documents (`Transition::withRequestScope()`, `Definition\RequestScope`).
  While the request is open and the record sits in the state it led to, the permissions follow
  the pick (`Support\RequestScopeResolver`, `Support\RequestScopeOverlay`, applied after the
  permission cache), and the answer can be refused until a picked field has changed
  (`requireChange()`). The pick is recorded in the history together with a snapshot; nothing new
  is stored. The dialog gains a field picker (`Forms\Components\RequestScopePicker`, fed by
  `Contracts\ProvidesRequestScopeTree`) and a document upload (`Contracts\StoresRequestAttachments`);
  both are optional and absent when the host binds nothing.
- `OpenRequest` carries the pick (`scope`, `hasScope()`, `attachmentIds()`, `requiresChange()`).
  The timeline shows the fields and documents of the entry that opened a request
  (`TransitionTimeline::getRequestScope()`), and `OpenRequestsEntry` gains a recap of every
  exchange, folded by default (`getExchangeRecap()`, `Support\RequestScopeLabels`).

## [0.3.0] - 2026-09-30

### Added
- The channels of a notification stop being a closed list. Beside the database and the
  mail the engine delivers itself, a host registers a **driver** for the channels of its
  own — a PEC, an external messaging service (`Contracts\NotificationChannelDriver`,
  seeded from the new `notifications.channel_drivers` configuration or registered on the
  new `Support\NotificationChannelDriverRegistry`). A notification that declares a
  custom channel is handed to its driver rendered, with its recipients and its channel
  configuration; timing, the dispatch job and the delivery log stay the engine's
  business. The Definition SDK takes a channel name beside the enum
  (`Notification::channel('pec', [...])`), the panel of the database-driven
  notifications lists the channels of the configuration, and `channel_type` of
  `workflow_notification_channels` is a string now — a migration makes the column free
  for the installs that already carry it.
- The rendered template — the placeholders filled, the title composed — is offered to
  the drivers through the new `Notifications\WorkflowNotification::renderedTemplate()`.

### Changed
- The code-first notifications travel through the same door: a prepared notification
  whose channel has a registered driver is delivered by it, like the configured ones.

## [0.2.0] - 2026-09-29

### Changed
- The handover of a record is the work of the engine, not of a form: the new
  `Services\OwnershipTransfer` moves the owner, gives the previous holder what a retention asks for,
  writes the handover down and raises `WorkflowOwnerChanged`. The panel of the assignments is one
  caller; a command, a job or an import is another. `RecordOwner` gained `exists()`, so a panel can
  tell whether a record carries the owner column at all.
- The clauses of "who may see what" are written once, in `Support\AccessibleStatesScope`: the engine
  (`ScopesAccessibleRecords`) and a host that keeps a list of its own call the same sentences — the
  two had drifted apart once, and the rows an assignment handed a person were missing from the list.
- A person as the panels and the columns show them — name, initials, the words of the host for their
  roles — is built in one place (`Support\UserSummary`) instead of five.
- The descriptions the formula editor shows beside a variable are **translated** now
  (`filament-flow::messages.formula_*`): they were written in the language of one office, in a
  package that ships to everybody.

### Added
- The refusal, at last: an assignment's access override is fully **three-valued** — `null` lets the
  call decide, `true` opens the record whatever the call says, `false` shuts the person out even
  where the call would open the door. The denial holds over the rules of the state, over a grant
  of the same kind, and over every opening of the record scope (`visibleTo()` and friends); the
  assignment row answers for it with the new `hasAccessDenial()`.
- The assignment panel can now **hand the record over**: it shows who holds it (the configured
  `state_access.owner_field`) and transfers it — with a choice of what the previous owner keeps:
  nothing, the eyes of an observer (`viewer` + view override) or the hands of a collaborator
  (`secondary`), and an optional note written into the assignment metadata. The change raises the
  new `WorkflowOwnerChanged` event, carrying the previous and next owner, the retention and the
  note.
- The panel now **explains itself**: it carries what the panel is for — what ownership means and
  what the previous holder keeps, what the roles of the assignees are, and the three readings of
  a permission (the call decides, allowed, shut out) — folded for whoever acts and open for
  whoever may not, where it is what tells them why the settings are not theirs. Set
  `showExplanation => false` for a bare panel.
- Every handover is **written down**: the panel records it in the new `workflow_owner_changes`
  table (who held the record, who holds it now, what the previous holder kept, the note and who
  made the change), beside firing `WorkflowOwnerChanged`.
- The new `OwnerColumn` shows a record's owner — the column named by
  `state_access.owner_field` — and, beside the name, the handovers it went through: from whom,
  when, and how many, with the note and what the previous holder kept in the tooltip.
  `RecordOwner` is the seam that reads the owner for a host that needs it in its own code.
- The cells of `OwnerColumn` and `AssignmentSummaryColumn` are **part of the row**: clicking them
  follows the record link of the table, like every other column (`->disabledClick()` for a host
  that wants them inert). Both read the relations the host already loaded — a list that eager
  loads the owner or the assignments spares them a query per row.
- The history of the handovers is readable in full: the panel keeps it in a **collapsible
  section** under the ownership one (`showHistory => false` to leave it out), and
  `OwnershipHistoryEntry` brings the same story to a form, a step or an infolist. Both read
  `OwnershipHistory`, the seam a host can call on its own.
- `AccessControlAction`: the assignment panel as a **dialog** — one button to open the room where
  the hands are dealt, mountable beside a record or pointed at one with `accessRecord()` /
  `accessRecordType()`, with `roleLabels()` for the words of the host and `superAdminOnly()` for
  the hosts that keep plain admins on the reading side. The panel itself accepts the same
  `superAdminOnly` prop when embedded as a section. The component inside the dialog carries a
  key of its own, so it never collides with another panel of the same class on the page — a
  collision Livewire answers with an empty placeholder, which is a dialog that opens empty.

### Changed
- The engine now says **whether it compared at all**. `field_changes` is an array in both cases the
  comparison runs — the paths that moved, or `[]` for a save that touched nothing — and stays
  `null` only when nobody compared (the row predates the setting, or it is off). The history reads
  the difference: a save that moved nothing says **"No field changed"** instead of laying out the
  values it carried as if they had moved, and the values of an entry that was never compared read
  under a fold of their own (`showSubmittedData()`), never as changed fields.
- The engine records **what moved**: every logged transition diffs the values it carried (see the
  `field_changes` configuration) and stores the delta in
  `workflow_transition_metadata.field_changes`, as `['path' => ['from' => …, 'to' => …]]`. A map is
  opened to its leaves, a list stays whole, and a transition that moved nothing records no
  metadata at all. The timeline shows that delta instead of dumping the whole form. With
  `field_changes.payload` the payload a transition was given counts as the delta too, for the
  hosts that write their values after the transition (so a refusal leaves nothing behind). A host
  that writes **before** it says what the record held a moment earlier
  (`withFieldValuesBefore()`) — without it there is nothing left to compare, and a save that
  changed a field would look like a save that changed nothing.
- A record can now say **how its own fields read**, through the new `HasFieldPresentation`
  contract (`FieldPresentation`: label, shape — text, pairs, table, files —, group, visibility),
  beside the existing `HasFieldLabels`. The timeline asks it for both sides of a change, falls
  back to `HasFieldLabels`, and then to a new generic `DefaultFieldPresenter`; the submitted data
  of older entries is flattened path by path and the empty paths are left out
  (`hideEmptyFields()`).
- The fields of an entry are **grouped by the block they belong to**, and a section with
  something to navigate folds each group into a `<details>` carrying its name and the count of
  its fields, with *Expand all* / *Collapse all* in the heading (`collapseGroups()`, native
  markup: no script needed). The record diff and the technical traces are folded on their own.
- A path nobody claims is now named with the **words of the key, translated**: the whole path
  first (`applicant.vat_number`), then its last step, then the same headlined — the same place
  the labels of a scheme come from. And the paths a host wants out of the history leave it
  entirely, submission and changes alike, through `hideFields()` (a path, a subtree, `*`
  wildcards), counted with the empty ones.
- The `StateBadge` reads like the history does: a translated label by default, the mark its
  kind deserves when the workflow named no icon (the start, an approval that ends the run, a
  refusal, a dot in the colour of the state in between), a "Final state" chip when the record
  does not leave it, the description the call gave the state (`description()`) and a line of
  the host under the badge (`extra()`). A state the workflow does not declare reads as its
  name rather than leaving the badge empty.
- The `AssignmentSummaryEntry` reads like the history does: a translated label by default, the
  roles of the assigned people in the **words of the host** (`roleLabels()`, a map or a
  callback; the same labels reach `AssignmentManager`, `AssigneeSelect` and
  `AssignmentSummaryColumn`), when the case was given and by whose hand, the state the
  permissions are read in, and the three permissions always in sight — granted, denied, or
  granted by an override — each with its accessible name. The avatar wears the colour of the
  kind of assignment instead of a colour of its own, and the override tint is left to the badge
  and to the permission it covers.
- The `TransitionTimeline` infolist component shows the history the engine records, instead
  of a slice of it. Every entry now wears the marker (colour and icon) the workflow gave its
  destination state, an absolute locale-aware date with the relative time beside it, the
  author with their email, the time spent in the previous state, the reason as its own
  callout, the notes in full, and a per-entry "Details" fold with the submitted form data,
  the field changes (before → after), the validation errors and — when the host asks — the
  record diff from the before/after snapshots and the IP address and browser of the author.
  Entries past `limit()` wait behind a "show more" fold instead of vanishing, and the
  component carries a translated label by default. New options: `loadLimit()`,
  `expandable()`, `showMetadata()`, `showIpAddress()`, `showSnapshots()`, `dateTimeFormat()`,
  `stateAttribute()`. Administrators now truly see the whole history: rows flagged
  `is_visible = false` appear to them with a "Hidden" badge (the old query hid them from
  everyone); counts and list always answer with the same rows. The package now ships a
  tiny `timeline.css` whose only rule keeps Alpine's `x-cloak` hidden until the framework
  boots, so the folded history never flashes before collapsing.
- `HasDatabaseTransitions` (1096 → 428 lines) split into four focused traits —
  `ChecksTransitionPermissions` (who may walk a transition), `ResolvesWorkflowStates` (the
  bridge between state classes and their rows), `ChecksTransitionGuards` (payload
  validation and access enforcement) and `ResolvesWorkflowActions` (the actions available
  on a model, and running one) — leaving the trait with the transition itself. No API
  change: the hosts see exactly the same methods.
- Role resolution has one seam: `WorkflowStateAccessService` now asks the configured
  `state_access.role_resolver` (through `AccessRuleEvaluator`) instead of resolving roles
  with its own fallbacks, so transition permissions, field permissions and state access
  rules always answer the same question the same way.
- The same treatment for the rest of the large services, none of them changed in behaviour:
  `WorkflowStateAccessService` (881 → 363, `EvaluatesAccessRules` +
  `ScopesAccessibleRecords`), `NotificationService` (717 → 377,
  `FindsNotificationTargets` + `DeliversNotifications`), `WorkflowFieldPermissionsService`
  (571 → 35, `ReadsFieldPermissions` + `ReadsCreationAndColumnPermissions` +
  `ResolvesFieldPermissionContext`), `WorkflowValidationService` (482 → 136,
  `AppliesValidationRules` + `EvaluatesValidationValues` + `ResolvesValidationContext`) and
  `WorkflowPlanner` (502 → 187, `DiffsWorkflowDefinition` + `ProjectsWorkflowRows`).

### Fixed
- A refused transition now reaches the form: `WorkflowValidationException` carries a
  validator with the engine messages (an empty one made the framework drop them),
  and `StateAction` can flash them and come back to the page
  (`ui.reload_form_on_validation_failure`).

### Fixed
- The notification configuration declared in `config/filament-flow.php` is now
  actually honoured, instead of only documented:
  `notifications.queue_connection` / `queue_name` / `retry_attempts` /
  `retry_backoff` drive `SendWorkflowNotification` (which no longer hardcodes
  3 tries / 60s backoff), `notifications.logging_enabled` switches off the
  delivery log, `notifications.channels.*.enabled` skips a disabled channel
  type, `notifications.default_delay_minutes` is used when a delayed
  notification does not set its own delay, `notifications.channels.mail.from_address`
  / `from_name` set the mail sender, and `notifications.default_channel` /
  `default_template_engine` are the defaults of the notification builder and of
  the channel form.
- Roles are resolved the same way on every authorization path: transition
  permissions (`HasDatabaseTransitions::checkRolePermission()`) and the
  `TransitionTimeline` / `AssignmentSummaryEntry` super-admin checks now go
  through the configured `state_access.role_resolver` instead of calling the
  model's own `hasAnyRole()`/`role` attribute directly. A host that keeps
  super admins or tenant roles outside the user model is no longer treated
  differently by the access rules and by the UI.
- Removed the `use_form_builder_helper` config key: it was documented but never
  read (the advanced form builder is the only implementation).

### Added
- **Workflow validation engine** (`WorkflowValidationService`): one pass that
  composes the field permissions of the state (visible, readonly, locked,
  **required**, validation rules), the rules declared on the transition, the host
  field rules (`FieldRuleSource`) and expression rules evaluated against the live
  form state. Errors come back keyed by form path, with labels, in
  `ValidationResult`.
- **Transitions are validated** wherever they run: `transitionTo()`,
  `executeAction()` and their callers throw `WorkflowValidationException` (a
  `ValidationException`) before writing anything. `forceTransitionTo()` is the
  documented escape hatch, `filament-flow.validation.enabled` turns the pass off.
- `ValidationRule` gained `type()` (laravel / registry / expression),
  `when()` (conditional validation), `expression()`, `label()` and
  `fieldLabel()`: a field can now carry several rule entries with different
  conditions and messages.
- `ValidationRuleRegistry` moved into the package (host applications register
  their own named rules once, for both the UI and the engine).
- `<x-filament-flow::validation-summary />`: a side drawer listing every error of
  the current form, grouped and clickable, including the errors on paths that have
  no component (virtual keys).
- `StateBulkActionGroup::forDatabaseRecord()`: bulk transitions for database-first
  workflows (string states), with per-record validation and a report of the
  failures.

### Fixed
- `WorkflowValidationException::getMessage()` now carries the rule failures
  (`review.score: The score must be at least 60.`) instead of the generic
  "The given data was invalid.", so logs, API responses and the simulator
  transcript are readable.

### Changed
- Static analysis raised from **PHPStan level 1 with a 12-entry baseline to level 5
  with no baseline**: model relations now carry generics
  (`@return HasMany<WorkflowStateField, $this>`), models declare their columns and
  relations (`@property` / `@property-read`), and the services type the collections
  and models they consume. The only remaining ignore is the documented
  `trait.unused` for the host-facing traits in `src/Concerns`.
- `StateAction` validates through the engine instead of keeping its own copy of
  the transition rules: the messages are attached to the components, the ones
  without a component are listed in the notification, and the page is refreshed
  with Livewire instead of being reloaded (`ui.reload_after_transition` restores
  the reload).
- The validation rules of a transition are no longer unique per field: a field can
  carry a Laravel rule and an expression rule at the same time.
- `StateBulkActionGroup::forDatabaseRecord` and the validation engine are covered
  by tests; the fixture workflows now fill the fields their states require.
- `HasDatabaseTransitions` (1201 lines) split by concern: the transition history
  (`logTransition()`, `extractTransitionNotes()`) moved to `LogsTransitionHistory`
  and the notification trigger to `TriggersTransitionNotifications`, both composed
  into the trait. No public API change.
- Code shared by several components moved to concerns: `ParsesStateCast`
  (`extractStateClass()`) and `HasRelationManagerForm` (the single-column
  relation-manager form), `ResolvesUserModel` (the host user model, previously
  duplicated in four models).

### Fixed
- `FilamentFlow::getStates()` called a non-existent `StateService::getAllStates()`
  and `FilamentFlow::canAccess()` called the protected `checkAccess()` with the
  arguments in the wrong order: both public helpers of the facade were fatal
  errors. They now go through the public API
  (`getAllStatesForModel()`, `checkAccess()` promoted to public).
- A **delayed code-first notification crashed the queue worker**: the job was
  dispatched with a `null` config id into an `int` typed constructor argument.
  The id is now nullable, the job skips the configuration lookup and dispatches
  the prepared payload (`NotificationService::sendPreparedNotification()`).
- `HasStateOptions` called `$this->getModel()` when a table column had no record,
  which no state column implements: the model is now resolved from the component
  (field model or table model) or the option list is empty.

### Added
- `Support\CanonicalJson`: canonical JSON comparison shared by the planners
  (`encode()`, `encodeOptional()`, `canonicalize()`). Array keys are sorted
  recursively so PostgreSQL `jsonb` reordering never produces a false "changed"
  result; `null` and `[]` stay equivalent for optional values.

### Fixed
- State aware components resolve the workflow of the **owner (tenant)** of the
  record: `StateService::getAllStatesForModel()`/`getStateMetadata()` accept a
  tenant, `StateTabs` gained `tenant()` and resolves it from a model instance,
  `StateSelectFilter` gained `tenant()` and `StateColumn` reads it from the
  record. Hosts that keep one workflow per owner no longer get empty state
  options, tabs or metadata.
- Access rules and field permissions now resolve roles the same way: the
  configured `state_access.role_resolver` is always honoured
  (`DefaultRoleResolver::hasAnyRole()`/`hasAllRoles()` read `getRoles()` instead
  of shortcutting to the model's own role checker).

### Added
- `StateTabs::data()`: the tabs as plain arrays (`state`, `label`, `color`,
  `icon`, `count`) for hosts that render the tabs themselves, and the tab `key`
  is now set so the state can be read back.
- `WorkflowStateAccessService::canCreate()` accepts the owner of the scoped
  workflow (`canCreate($modelClass, $user, $tenantId)`), so hosts with one
  workflow per owner can check create access for that owner.
- Role overrides in the Definition SDK: `StateField::forRole($role, Closure)` refines
  a per-state field rule for a role (`RoleOverride`); only the declared attributes
  are persisted. They are written by `WorkflowApplier`, diffed by `WorkflowPlanner`
  (`updated_state_fields`, `Safe`), restored by `StateField::fromArray()` and
  included in the revision snapshot.
- Nested field paths in state field rules: `WorkflowFieldPermissionsService::permissionFor()`
  resolves dotted paths (a rule on `costs` also covers `costs.amount`, the most
  specific rule wins attribute by attribute, role overrides are applied after
  every base rule of the chain). `HasStateAccess::isFieldVisible()` and
  `isFieldReadonly()` accept dotted paths.
- Typed Workflow Definition SDK (`RoBYCoNTe\FilamentFlow\Definition`):
  `WorkflowDefinition`, `State`, `StateField`, `Transition`, `SideEffect`,
  `ValidationRule` and the `Visibility`, `Mutability`, `SideEffectType` enums,
  with `toArray()`/`fromArray()` round-trip.
- Workflow planning layer (`RoBYCoNTe\FilamentFlow\Definition\Planning`):
  `WorkflowPlanner`, `WorkflowChangePlan`, `WorkflowChange`, `PlanOptions`,
  `MutationClass` and the `WorkflowConflictException`.
- Workflow applier and revisions: `WorkflowApplier` (model-agnostic, transactional),
  `WorkflowSnapshotService`, the `workflows.schema_version` column and the
  `workflow_snapshots` table.
- Typed scheduled checks, access rules and notifications in the Definition SDK:
  `ScheduledCheck`, `AccessRule`, `Notification`, `Recipient` plus the
  `ScheduledCheckCondition`, `ScheduledCheckAction`, `ScheduledCheckFrequency`,
  `AccessType`, `AccessOperator`, `NotificationTrigger`, `NotificationTiming`,
  `NotificationPriority`, `NotificationChannel` and `RecipientType` enums.
  Attachable to `WorkflowDefinition`, `State` and `Transition`, with
  `toArray()`/`fromArray()` round-trip.
- `WorkflowPlanner` detects `added_*` / `updated_*` / `removed_*` changes for
  scheduled checks, access rules and notifications (removals are breaking);
  `WorkflowApplier` reconciles them (recipients, channels and one template per
  channel), and `WorkflowSnapshotService` includes them in revisions.
- `ScheduledCheckRunner` resolves `notification_name` / `transition_name`
  references, so definitions stay valid across revisions.
- `WorkflowApplier::apply()` and `WorkflowSnapshotService::snapshot()` accept an
  optional explicit revision version, so a host can align a workflow revision with
  its own version counter (e.g. a scheme version).

### Removed
- Unused, untyped `Configuration\WorkflowConfiguration`, `StateConfiguration`,
  `TransitionConfiguration` and `FieldConfiguration` (dead code, replaced by the
  typed Definition SDK).

## [0.1.1] - 2026-05-20

### Changed
- Include changelog content directly in GitHub Release body instead of auto-generated notes

## [0.1.0] - 2026-05-20

### Added
- Initial release of Filament Flow
- Workflow management integration with Spatie Laravel Model States
- Visual state transition UI components for Filament
- Database-driven workflow definitions
- State access control
- Workflow notifications
- Custom forms for state transitions
- Filament panel integration via `HasFilamentFlow` trait
- Configuration publishing via `filament-flow:install`
- Documentation site with guides and API reference
