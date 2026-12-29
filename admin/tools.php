<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tool matrix: which tools each profile may use, and the approval mode of each write tool.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_pluginiaconnect\form\tools_form;
use local_pluginiaconnect\local\tools_matrix;
use local_pluginiaconnect\output\tools_review;

admin_externalpage_setup('local_pluginiaconnect_tools');
require_capability('moodle/site:config', context_system::instance());

$component = 'local_pluginiaconnect';
$url = new moodle_url('/local/pluginiaconnect/admin/tools.php');

// Shows what saving would change, without saving (0.6.0). With nothing to change there is nothing to review.
$showreview = static function (array $cells, array $approvals, bool $stale) use ($component, $url): void {
    // Read when the page is drawn: the renderer the global holds at this point of the script is not always the final one.
    global $OUTPUT;
    $diff = tools_matrix::diff($cells, $approvals);
    if (!$diff['cells'] && !$diff['approvals']) {
        redirect($url, get_string('tools_review_nothing', $component), null, \core\output\notification::NOTIFY_INFO);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('tools_review', $component));
    echo $OUTPUT->render_from_template(
        'local_pluginiaconnect/tools_review',
        (new tools_review($diff, $url, $stale))->export_for_template($OUTPUT)
    );
    echo $OUTPUT->footer();
};

// The two buttons of the review page: save the changes it showed, or go back to the form with them still chosen.
$review = optional_param('review', '', PARAM_ALPHA);
$draft = null;
if ($review === 'apply' || $review === 'edit') {
    require_sesskey();
    $result = tools_matrix::review_action(
        $review,
        required_param('changes', PARAM_RAW),
        optional_param('basis', '', PARAM_ALPHANUM)
    );
    if ($result['outcome'] === tools_matrix::REVIEW_STALE) {
        // Somebody else saved in the meantime: the comparison is shown again, against what is saved now.
        $showreview($result['cells'], $result['approvals'], true);
        exit;
    }
    if ($result['outcome'] === tools_matrix::REVIEW_SAVED) {
        redirect(
            $url,
            get_string('tools_saved', $component, $result['changed']),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    $draft = [$result['cells'], $result['approvals']];
}

$form = new tools_form($url, ['rows' => tools_matrix::rows(), 'draft' => $draft]);

if ($draft === null && ($data = $form->get_data())) {
    [$cells, $approvals] = $form->to_matrix($data);
    if (!empty($data->comparebutton)) {
        $showreview($cells, $approvals, false);
        exit;
    }
    $changed = tools_matrix::save($cells, $approvals);
    redirect(
        $url,
        get_string('tools_saved', $component, $changed),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('tools', $component));
echo html_writer::tag('p', get_string('tools_intro', $component));
if ($draft !== null) {
    echo $OUTPUT->notification(get_string('tools_review_draft', $component), \core\output\notification::NOTIFY_WARNING, false);
}
$form->display();
echo $OUTPUT->footer();
