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

namespace local_pluginiaconnect;

use local_pluginiaconnect\form\approval_form;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_pluginiaconnect\form\approval_form::class)]
/**
 * Tests of the form that approves or rejects a change: which summary each form stands for.
 *
 * @package    local_pluginiaconnect
 * @copyright  2026 RSMAX Consulting S.L. (Pluginia)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_pluginiaconnect\form\approval_form
 */
final class approval_form_test extends \advanced_testcase {
    /**
     * The hash of the summary a rendered form carries.
     *
     * @param approval_form $form Form.
     * @return string
     */
    private function rendered_hash(approval_form $form): string {
        $html = $form->render();
        $this->assertSame(1, preg_match('/<input[^>]*name="summaryhash"[^>]*>/', $html, $input));
        $this->assertSame(1, preg_match('/value="([0-9a-f]*)"/', $input[0], $value));
        return $value[1];
    }

    /**
     * When the summary changed between showing and approving, the page shows the new summary and asks
     * again. The form it shows then must stand for the summary now on screen: if it repeated the hash it
     * had just received, every further approval would be answered "the situation changed" and the user
     * could never approve the change they are looking at.
     */
    public function test_form_shown_again_after_a_change_carries_the_summary_on_screen(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $url = new \moodle_url('/local/pluginiaconnect/approve.php', ['id' => 5]);
        $PAGE->set_url($url);
        $seen = hash('sha256', 'Hide the activity. Currently visible.');
        $current = hash('sha256', 'Hide the activity. Currently hidden.');

        approval_form::mock_submit(['id' => 5, 'summaryhash' => $seen, 'approve' => 'Approve']);

        // The form that reads the submission answers with what the browser sent: the summary the user saw.
        // It is what the server compares with the current summary, so it must never be replaced.
        $submitted = new approval_form($url, ['id' => 5, 'summaryhash' => $current]);
        $data = $submitted->get_data();
        $this->assertNotNull($data);
        $this->assertSame($seen, $data->summaryhash);
        $this->assertNotEmpty($data->approve);

        // The form shown again, with the new summary above it, carries the hash of that new summary.
        $shownagain = new approval_form($url, ['id' => 5, 'summaryhash' => $current, 'fresh' => true]);
        $this->assertSame($current, $this->rendered_hash($shownagain));
    }

    /**
     * Opening the page (nothing submitted) gives a form with the hash of the summary shown.
     */
    public function test_form_of_a_first_visit_carries_the_summary_shown(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $url = new \moodle_url('/local/pluginiaconnect/approve.php', ['id' => 7]);
        $PAGE->set_url($url);
        $current = hash('sha256', 'Summary');

        $form = new approval_form($url, ['id' => 7, 'summaryhash' => $current]);
        $this->assertNull($form->get_data());
        $this->assertSame($current, $this->rendered_hash($form));
    }
}
