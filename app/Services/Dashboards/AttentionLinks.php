<?php

namespace App\Services\Dashboards;

/**
 * Where an attention card should take the reader: the screen that holds the thing it is about ("14 books are overdue" -> the
 * overdue report).
 *
 * A card is matched by the wording of its title, per dashboard, because the cards are built from several places and a link is a
 * property of what the card says, not of how it was computed. A card with no match, or on a dashboard with no screen for it,
 * gets no link; none is invented. Only for a reader who acts on the card (the lens's mode is "act"): a board member or an overview
 * reader is told what to ask, not sent to a screen.
 *
 * The paths are the screens that exist in the web app (lms_k12); a path here that is not a page there would be a dead link.
 */
class AttentionLinks
{
    /** slug => list of [title pattern, path, link text]; the first match wins. */
    private const RULES = [
        'library' => [
            ['/overdue|past (?:their|its) due|fall due/i', '/library/issue_overdue_report', 'Open the overdue report'],
            ['/issued|borrowing|borrowed/i', '/library/report', 'Open the library reports'],
        ],
        'admissions' => [
            ['/follow-up/i', '/admissions/admission_followUp', 'Open follow-ups'],
            ['/registered|registration/i', '/admissions/admission_registration', 'Open registrations'],
            ['/enquir/i', '/admissions/admission_enquiry', 'Open enquiries'],
        ],
        'students' => [
            ['/\bleft\b/i', '/students/search_student', 'Search students'],
        ],
        'fees' => [
            ['/collected in the last|collected in the past|No fee was collected/i', '/fees/collect', 'Open fee collection'],
            ['/owes|collected|overdue|outstanding|dues|demanded/i', '/fees/reports', 'Open fee reports'],
        ],
        'attendance' => [
            ['/./', '/attendance/reports', 'Open attendance reports'],
        ],
        'exam' => [
            ['/no exam marks/i', '/exam/marks-entry', 'Open marks entry'],
            ['/./', '/exam/progress-report', 'Open the progress report'],
        ],
        'timetable' => [
            ['/./', '/front_desk/create-timetable', 'Open the timetable'],
        ],
        'inventory' => [
            ['/requisition/i', '/Inventory/requisition_form_approved', 'Open requisitions'],
            ['/minimum|stock/i', '/Inventory/overall_item_report', 'Open the item report'],
        ],
        'hostel' => [
            ['/no one allocated|no room left/i', '/hostel/hostel-room-allocation', 'Open room allocation'],
        ],
        'transport' => [
            ['/more students than seats|over|capacity/i', '/Transportation/van_summery_report', 'Open the van summary'],
            ['/idle|no student|unused|not in use/i', '/Transportation/map_route_bus', 'Open route-bus mapping'],
        ],
        'inward-outward' => [
            ['/file location/i', '/inward_outward/add_physical_file_location', 'Open file locations'],
            ['/./', '/inward_outward/inward-register', 'Open the register'],
        ],
    ];

    /**
     * @param array<int, array<string, mixed>> $items The dashboard's attention items.
     * @param array{mode?: string} $lens
     * @return array<int, array<string, mixed>>
     */
    public static function apply(string $slug, array $items, array $lens): array
    {
        $rules = self::RULES[$slug] ?? [];

        if ($rules === [] || ($lens['mode'] ?? '') !== 'act') {
            return $items;
        }

        foreach ($items as $i => $item) {
            if (! is_array($item) || isset($item['link'])) {
                continue;
            }

            foreach ($rules as [$pattern, $path, $label]) {
                if (preg_match($pattern, (string) ($item['title'] ?? '')) === 1) {
                    $items[$i]['link'] = ['label' => $label, 'href' => $path];

                    break;
                }
            }
        }

        return $items;
    }
}
