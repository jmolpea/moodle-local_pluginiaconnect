@local @local_pluginiaconnect
Feature: Approving the course-building changes requested by an AI assistant
  In order to stay in control of how an assistant builds my course
  As a teacher
  I need to see the structure of a plan or the deletion it asks for, and approve or reject it myself

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Terry     | Teacher  | teacher1@example.com |
    And the following "courses" exist:
      | fullname     | shortname |
      | Statistics I | STAT1     |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | STAT1  | editingteacher |
    And the following config values are set as admin:
      | enabled                        | 1 | local_pluginiaconnect |
      | directmode                     | 1 | local_pluginiaconnect |
      | allowloopback                  | 1 | local_pluginiaconnect |
      | tool_apply_course_plan_teacher | 1 | local_pluginiaconnect |
      | tool_delete_built_item_teacher | 1 | local_pluginiaconnect |
    And the following "local_pluginiaconnect > clients" exist:
      | name            |
      | Build assistant |
    And the following "local_pluginiaconnect > connections" exist:
      | user     | client          | profile | endpoint | scopes                                                     |
      | teacher1 | Build assistant | teacher | build    | profile courses.read build.read build.write offline_access |

  Scenario: The teacher sees the structure of a course plan with its warnings, approves it and the course is built
    Given the following "local_pluginiaconnect > pending build changes" exist:
      | user     | client          | tool              | course | section           | page               |
      | teacher1 | Build assistant | apply_course_plan | STAT1  | Module 1. Devices | Welcome to devices |
    And I log in as "teacher1"
    And I follow "Preferences" in the user menu
    And I follow "My AI connections"
    And I should see "Changes waiting for your approval"
    When I follow "Review"
    Then I should see "Approve a change requested by an AI assistant"
    And I should see "Nothing has been changed yet"
    And I should see "apply_course_plan"
    And I should see "Module 1. Devices" in the "[data-region=pc-approval-summary]" "css_element"
    And I should see "Welcome to devices" in the "[data-region=pc-approval-summary]" "css_element"
    And I should see "Check your understanding" in the "[data-region=pc-approval-summary]" "css_element"
    And I should see "Warnings:" in the "[data-region=pc-approval-summary]" "css_element"
    And I should see "The course is visible" in the "[data-region=pc-approval-summary]" "css_element"
    And I should see "if any part fails, nothing is applied" in the "[data-region=pc-approval-summary]" "css_element"
    And I should not see "<p>" in the "[data-region=pc-approval-summary]" "css_element"
    And I am on "Statistics I" course homepage
    And I should not see "Module 1. Devices"
    And I follow "Preferences" in the user menu
    And I follow "My AI connections"
    And I follow "Review"
    And I press "Approve"
    And I should see "The change was applied."
    And I should not see "Changes waiting for your approval"
    And I am on "Statistics I" course homepage
    And I should see "Module 1. Devices"
    And I should see "Welcome to devices"
    And I should see "Check your understanding"

  Scenario: The teacher rejects a course plan and the course is not changed
    Given the following "local_pluginiaconnect > pending build changes" exist:
      | user     | client          | tool              | course | section           | page               |
      | teacher1 | Build assistant | apply_course_plan | STAT1  | Module 1. Devices | Welcome to devices |
    And I log in as "teacher1"
    And I follow "Preferences" in the user menu
    And I follow "My AI connections"
    When I follow "Review"
    And I press "Reject"
    Then I should see "The change was rejected. Nothing was changed."
    And I should not see "Changes waiting for your approval"
    And I am on "Statistics I" course homepage
    And I should not see "Module 1. Devices"
    And I should not see "Welcome to devices"
    And I should not see "Check your understanding"

  Scenario: The approval of the deletion of a built activity shows the DELETE warning
    Given the following "activities" exist:
      | activity | course | name      | idnumber |
      | page     | STAT1  | Old draft | built1   |
    And the following "local_pluginiaconnect > built activities" exist:
      | activity | user     |
      | built1   | teacher1 |
    And the following "local_pluginiaconnect > pending build changes" exist:
      | user     | client          | tool              | activity |
      | teacher1 | Build assistant | delete_built_item | built1   |
    And I log in as "teacher1"
    And I follow "Preferences" in the user menu
    And I follow "My AI connections"
    When I follow "Review"
    Then I should see "delete_built_item"
    And I should see "Delete the activity" in the "[data-region=pc-approval-summary]" "css_element"
    And I should see "Old draft" in the "[data-region=pc-approval-summary]" "css_element"
    And I should see "WARNING: DELETE" in the "[data-region=pc-approval-summary]" "css_element"
    And I press "Approve"
    And I should see "The change was applied."
    And I am on "Statistics I" course homepage
    And I should not see "Old draft"
