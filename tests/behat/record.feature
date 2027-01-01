@local @local_examreview @javascript @accessibility
Feature: Record of a review and overview for the exam office
  In order to answer questions after the review
  As a manager
  I read who has done what, and see which objections wait

  Background:
    Given the following config values are set as admin:
      | enabled | 1 | local_examreview |
    And the following "courses" exist:
      | fullname           | shortname |
      | Physics & Computing | PHY      |
    And the following "users" exist:
      | username | firstname | lastname |
      | alex     | Alex      | Weber    |
      | mia      | Mia       | Keller   |
      | ben      | Ben       | Okafor   |
    And the following "users" exist:
      | username | firstname | lastname |
      | olga     | Olga      | Brandt   |
    And the following "system role assigns" exist:
      | user | course               | role    |
      | olga | Acceptance test site | manager |
    And the following "course enrolments" exist:
      | user | course | role           |
      | alex | PHY    | editingteacher |
      | mia  | PHY    | student        |
      | ben  | PHY    | student        |
    And the following "activities" exist:
      | activity | name       | course | idnumber | preferredbehaviour |
      | quiz     | Final exam | PHY    | exam     | deferredfeedback   |
    And the following "question categories" exist:
      | contextlevel    | reference | name |
      | Activity module | exam      | Exam |
    And the following "questions" exist:
      | questioncategory | qtype     | name   | questiontext                       |
      | Exam             | truefalse | First  | Force is mass times acceleration.  |
      | Exam             | truefalse | Second | Sound travels faster than light.   |
    And quiz "Final exam" contains the following questions:
      | question | page |
      | First    | 1    |
      | Second   | 1    |
    And user "mia" has attempted "Final exam" with responses:
      | slot | response |
      | 1    | True     |
      | 2    | False    |
    And user "ben" has attempted "Final exam" with responses:
      | slot | response |
      | 1    | False    |
      | 2    | False    |
    And the following "local_examreview > reviews" exist:
      | quiz       | allowwhole |
      | Final exam | 1          |
    And the following "local_examreview > objections" exist:
      | quiz       | user | slot | text                       |
      | Final exam | mia  | 2    | In steel it is 5900 m/s.   |
      | Final exam | ben  | 2    | In water it is faster too. |

  Scenario: The record of one exam and the overview of all exams
    Given I am on the "Final exam" "local_examreview > record" page logged in as olga
    Then I should see "Objection sent" in the "region-main" "region"
    And I should see "Ben Okafor" in the ".examreview-table" "css_element"
    And the page should meet accessibility standards
    When I set the field "Whose steps" to "Mia Keller"
    And I click on "Show" "button" in the "region-main" "region"
    Then I should see "Objection sent"
    And I should not see "Ben Okafor" in the ".examreview-table" "css_element"
    When I am on course index
    And I navigate to "Exam reviews of all courses" in current page administration
    Then I should see "Final exam"
    And I should see "Open: 2"
    And the page should meet accessibility standards
    When I follow "Overdue"
    Then I should see "No review fits this choice."

  Scenario: A teacher has no access to the record
    Given I am on the "Final exam" "local_examreview > review" page logged in as alex
    Then "Record" "link" should not exist in the "region-main" "region"
