<?php

/**
 * --------------------------------------------------------------------------
 * File path + filename: app/Fields/Minutes.php
 * --------------------------------------------------------------------------
 * Purpose:
 * - ACF field group for the Minutes CPT.
 *
 * Meeting types:
 * - Board and Committee meetings record attendees by selecting Leadership
 *   entries ("Leaders present"). Name and role are copied into the minutes
 *   on save (see App\Support\Minutes\MinutesEditor) so the record stays
 *   historically accurate when roles change later.
 * - Membership meetings record a total attendee count only.
 *
 * Backwards compatibility:
 * - Existing field names are unchanged (meeting_type_select, meeting_details,
 *   attendance_count, attendees, motions, action_items, attachments, ...).
 * - The old typed "Attendees" repeater is still registered so existing data
 *   loads. It is only shown in the editor on minutes that already have rows.
 * - Meeting Type moved from the sidebar into the Overview tab so the
 *   attendance fields can show/hide by type. The field name is unchanged and
 *   the taxonomy stays the source of truth (see app/Support/CPT/minutes.php).
 *
 * Leader selectors:
 * - Choices are filled at runtime from the Leadership CPT
 *   (App\Support\Minutes\MinutesEditor::populateLeaderChoices).
 * - Stored value is the Leadership post ID.
 */

namespace App\Fields;

use Log1x\AcfComposer\Field;
use StoutLogic\AcfBuilder\FieldsBuilder;

class Minutes extends Field
{
    /**
     * Stable key of the Meeting Type field, used by conditional logic inside
     * repeaters (the builder cannot resolve parent field names there).
     */
    public const MEETING_TYPE_KEY = 'field_minutes_meeting_type';

    public function fields(): array
    {
        $main = new FieldsBuilder('minutes_main', [
            'title' => 'Minutes (Details)',
        ]);

        $main->setLocation('post_type', '==', 'minutes');

        $type = self::MEETING_TYPE_KEY;

        /* ------------------------------------------------------------------ */
        /* OVERVIEW                                                            */
        /* ------------------------------------------------------------------ */
        $main
            ->addTab('Overview')
            ->addRadio('meeting_type_select', [
                'label'         => 'Meeting Type',
                'choices'       => [
                    'board'      => 'Board Meeting',
                    'committee'  => 'Committee Meeting',
                    'membership' => 'Membership Meeting',
                ],
                'layout'        => 'horizontal',
                'return_format' => 'value',
                'required'      => 1,
                'instructions'  => 'Controls how minutes are grouped on the archive and which attendance fields apply.',
            ])
                ->setCustomKey($type)
            ->addGroup('meeting_details', [
                'label'  => 'Meeting Details',
                'layout' => 'block',
            ])
                ->addDatePicker('meeting_date', [
                    'label'          => 'Meeting Date',
                    'required'       => 1,
                    'display_format' => 'F j, Y',
                    'return_format'  => 'Y-m-d',
                ])
                ->addText('meeting_location', [
                    'label' => 'Location',
                ])
            ->endGroup()
            ->addSelect('presided_by', [
                'label'         => 'Presided By',
                'instructions'  => 'Who chaired the meeting.',
                'choices'       => [],
                'allow_null'    => 1,
                'ui'            => 1,
                'return_format' => 'value',
                'wrapper'       => ['width' => '50'],
            ])
                ->setCustomKey('field_minutes_presided_by')
            ->addSelect('recorded_by', [
                'label'         => 'Recorded By',
                'instructions'  => 'Who took the minutes. Defaults to the Secretary on new minutes.',
                'choices'       => [],
                'allow_null'    => 1,
                'ui'            => 1,
                'return_format' => 'value',
                'wrapper'       => ['width' => '50'],
            ])
                ->setCustomKey('field_minutes_recorded_by')
            ->addTextarea('recap_summary', [
                'label'        => 'Recap Summary',
                'instructions' => 'Short, high-level recap (a paragraph or two).',
                'rows'         => 4,
                'new_lines'    => 'br',
            ]);

        /* ------------------------------------------------------------------ */
        /* ATTENDANCE                                                          */
        /* ------------------------------------------------------------------ */
        $main
            ->addTab('Attendance')

            ->addNumber('attendance_count', [
                'label'        => 'Membership Attendance',
                'min'          => 0,
                'append'       => 'attendees',
                'instructions' => 'Total number of members present (shown as “xx attendees”).',
            ])
                ->conditional($type, '==', 'membership')

            ->addCheckbox('attendee_leaders', [
                'label'         => 'Leaders Present',
                'instructions'  => 'Tick everyone who attended. Name and role are taken from Leadership; anyone in the group who is not ticked is listed as absent.',
                'choices'       => [],
                'layout'        => 'vertical',
                'return_format' => 'value',
                'toggle'        => 0,
                'allow_custom'  => 0,
            ])
                ->setCustomKey('field_minutes_attendee_leaders')
                ->conditional($type, '==', 'board')
                    ->or($type, '==', 'committee')

            ->addRepeater('attendee_role_overrides', [
                'label'        => 'Role Overrides (optional)',
                'instructions' => 'Only needed when someone attended in a different capacity than their Leadership positions, e.g. just "President".',
                'button_label' => 'Add Role Override',
                'layout'       => 'table',
                'min'          => 0,
            ])
                ->setCustomKey('field_minutes_attendee_role_overrides')
                ->conditional($type, '==', 'board')
                    ->or($type, '==', 'committee')
                ->addSelect('leader', [
                    'label'         => 'Leader',
                    'choices'       => [],
                    'allow_null'    => 1,
                    'ui'            => 1,
                    'return_format' => 'value',
                ])
                    ->setCustomKey('field_minutes_role_override_leader')
                ->addText('role', [
                    'label' => 'Role shown in minutes',
                ])
                    ->setCustomKey('field_minutes_role_override_role')
            ->endRepeater()

            // Legacy typed attendees. Kept so existing minutes keep their data;
            // hidden in the editor when empty (MinutesEditor::hideEmptyLegacyAttendees).
            ->addRepeater('attendees', [
                'label'        => 'Attendees (typed, older minutes)',
                'button_label' => 'Add Attendee',
                'layout'       => 'row',
                'min'          => 0,
                'instructions' => 'Entered before the Leaders Present selector existed. Shown on the website only when no leaders are ticked above.',
            ])
                ->addText('name', [
                    'label'    => 'Name',
                    'required' => 1,
                ])
                ->addText('role', [
                    'label'        => 'Title (optional)',
                    'instructions' => 'Example: Treasurer, Events Lead, Safety Coordinator',
                ])
            ->endRepeater();

        /* ------------------------------------------------------------------ */
        /* DECISIONS                                                           */
        /* ------------------------------------------------------------------ */
        $main
            ->addTab('Decisions')
            ->addRepeater('motions', [
                'label'        => 'Motions / Decisions',
                'button_label' => 'Add Motion / Decision',
                'layout'       => 'block',
                'min'          => 0,
            ])
                ->addTextarea('motion_text', [
                    'label'    => 'Motion / Decision',
                    'rows'     => 3,
                    'required' => 1,
                ])
                ->addSelect('outcome', [
                    'label'         => 'Outcome',
                    'choices'       => [
                        'info'     => 'Info / Discussed',
                        'tabled'   => 'Tabled',
                        'approved' => 'Approved',
                        'rejected' => 'Rejected',
                    ],
                    'default_value' => 'info',
                    'ui'            => 1,
                ])

                // Board / Committee: pick from Leadership.
                ->addSelect('moved_by_leader', [
                    'label'         => 'Moved By',
                    'choices'       => [],
                    'allow_null'    => 1,
                    'ui'            => 1,
                    'return_format' => 'value',
                    'wrapper'       => ['width' => '50'],
                ])
                    ->setCustomKey('field_minutes_motion_moved_by_leader')
                    ->conditional($type, '==', 'board')
                        ->or($type, '==', 'committee')
                ->addSelect('seconded_by_leader', [
                    'label'         => 'Seconded By',
                    'choices'       => [],
                    'allow_null'    => 1,
                    'ui'            => 1,
                    'return_format' => 'value',
                    'wrapper'       => ['width' => '50'],
                ])
                    ->setCustomKey('field_minutes_motion_seconded_by_leader')
                    ->conditional($type, '==', 'board')
                        ->or($type, '==', 'committee')

                // Membership: any member can move/second, so plain text.
                ->addText('moved_by_text', [
                    'label'   => 'Moved By',
                    'wrapper' => ['width' => '50'],
                ])
                    ->setCustomKey('field_minutes_motion_moved_by_text')
                    ->conditional($type, '==', 'membership')
                ->addText('seconded_by_text', [
                    'label'   => 'Seconded By',
                    'wrapper' => ['width' => '50'],
                ])
                    ->setCustomKey('field_minutes_motion_seconded_by_text')
                    ->conditional($type, '==', 'membership')

                ->addNumber('votes_for', [
                    'label'   => 'Votes For',
                    'min'     => 0,
                    'wrapper' => ['width' => '33'],
                ])
                    ->setCustomKey('field_minutes_motion_votes_for')
                ->addNumber('votes_against', [
                    'label'   => 'Votes Against',
                    'min'     => 0,
                    'wrapper' => ['width' => '33'],
                ])
                    ->setCustomKey('field_minutes_motion_votes_against')
                ->addNumber('votes_abstain', [
                    'label'   => 'Abstentions',
                    'min'     => 0,
                    'wrapper' => ['width' => '33'],
                ])
                    ->setCustomKey('field_minutes_motion_votes_abstain')

                ->addTextarea('notes', [
                    'label'     => 'Notes (optional)',
                    'rows'      => 3,
                    'new_lines' => 'br',
                ])
            ->endRepeater();

        /* ------------------------------------------------------------------ */
        /* ACTION ITEMS                                                        */
        /* ------------------------------------------------------------------ */
        $main
            ->addTab('Action Items')
            ->addCheckbox('carry_forward_items', [
                'label'         => 'Carry Forward Open Items',
                'instructions'  => 'Open or in-progress items from the previous meeting of this type. Ticked items are added to the list below when you save.',
                'choices'       => [],
                'layout'        => 'vertical',
                'return_format' => 'value',
            ])
                ->setCustomKey('field_minutes_carry_forward_items')
            ->addRepeater('action_items', [
                'label'        => 'Action Items',
                'button_label' => 'Add Action Item',
                'layout'       => 'row',
                'min'          => 0,
            ])
                ->addText('task', [
                    'label'    => 'Task',
                    'required' => 1,
                ])
                ->addSelect('owner_leader', [
                    'label'         => 'Owner',
                    'choices'       => [],
                    'allow_null'    => 1,
                    'ui'            => 1,
                    'return_format' => 'value',
                ])
                    ->setCustomKey('field_minutes_action_owner_leader')
                ->addText('owner', [
                    'label'        => 'Owner (if not a leader)',
                    'instructions' => 'Only used when no leader is selected above.',
                ])
                ->addDatePicker('due_date', [
                    'label'          => 'Due Date',
                    'display_format' => 'F j, Y',
                    'return_format'  => 'Y-m-d',
                ])
                ->addSelect('status', [
                    'label'         => 'Status',
                    'choices'       => [
                        'open'        => 'Open',
                        'in_progress' => 'In Progress',
                        'done'        => 'Done',
                    ],
                    'default_value' => 'open',
                    'ui'            => 1,
                ])
            ->endRepeater();

        /* ------------------------------------------------------------------ */
        /* ATTACHMENTS                                                         */
        /* ------------------------------------------------------------------ */
        $main
            ->addTab('Attachments')
            ->addFile('official_pdf', [
                'label'         => 'Official PDF (optional)',
                'return_format' => 'array',
                'mime_types'    => 'pdf',
            ])
            ->addRepeater('attachments', [
                'label'        => 'Additional Attachments',
                'button_label' => 'Add Attachment',
                'layout'       => 'row',
                'min'          => 0,
            ])
                ->addFile('file', [
                    'label'         => 'File',
                    'return_format' => 'array',
                ])
                ->addText('label', [
                    'label' => 'Label (optional)',
                ])
            ->endRepeater();

        return $main->build();
    }
}
