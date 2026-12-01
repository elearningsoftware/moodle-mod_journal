@mod @mod_journal @javascript
Feature: Teachers can collapse individual journal entries
  In order to review long entries in a course with many participants
  As a teacher
  I need to collapse and expand each participant without losing feedback

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course1  | C1        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email            |
      | teacher1 | Teacher   | 1        | teacher1@asd.com |
      | student1 | Student   | 1        | student1@asd.com |
      | student2 | Student   | 2        | student2@asd.com |
      | student3 | Student   | 3        | student3@asd.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | student3 | C1     | student        |
    And the following "activities" exist:
      | activity | name         | course | idnumber |
      | journal  | Test journal | C1     | journal1 |
    And I am on the "journal1" "Activity" page logged in as "student1"
    And I press "Start or edit my journal entry"
    And I set the field "Entry" to "Student 1 reply"
    And I press "Save changes"
    And I am on the "journal1" "Activity" page logged in as "student2"
    And I press "Start or edit my journal entry"
    And I set the field "Entry" to "Student 2 reply"
    And I press "Save changes"
    And I am on the "journal1" "Activity" page logged in as "teacher1"
    And I follow "View 2 journal entries"

  Scenario: Collapsing one participant leaves the other entry visible and preserves unsaved feedback
    Given I set the field "Student 1 Grade" to "80"
    And I set the field "Student 1 Feedback" to "Well done"
    When I click on "//summary[contains(., 'Student 1')]" "xpath_element"
    Then I should not see "Student 1 reply"
    And I should see "Student 2 reply"
    And I should see "Student 1" in the "//summary[contains(., 'Student 1')]" "xpath_element"
    And I should see "Needs grading" in the "//summary[contains(., 'Student 1')]" "xpath_element"
    And I should see "Last edited" in the "//summary[contains(., 'Student 1')]" "xpath_element"
    When I press enter
    Then I should see "Student 1 reply"
    And the field "Student 1 Grade" matches value "80"
    And the field "Student 1 Feedback" matches value "Well done"
    When I click on "//summary[contains(., 'Student 1')]" "xpath_element"
    And I press "Save all my feedback"
    Then I should see "Feedback updated for 1 entries"
    And the field "Student 1 Grade" matches value "80"
    And the field "Student 1 Feedback" matches value "Well done"

  Scenario: A participant without an entry can also be collapsed
    Given I should see "No entry" in the "//details[summary[contains(., 'Student 3')]]" "xpath_element"
    When I click on "//summary[contains(., 'Student 3')]" "xpath_element"
    Then I should not see "No entry"
    And I should see "Student 1 reply"
    And I should see "Student 3" in the "//summary[contains(., 'Student 3')]" "xpath_element"
    When I press enter
    Then I should see "No entry" in the "//details[summary[contains(., 'Student 3')]]" "xpath_element"
