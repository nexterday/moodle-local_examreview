@local @local_examreview @javascript @accessibility
Feature: Decide about objections
  In order to answer students fairly and quickly
  As a teacher
  I need to see answer, mark and objection together and go from one to the next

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

  Scenario: Two objections to the same question, one after the other
    Given I am on the "Final exam" "local_examreview > review" page logged in as alex
    When I click on "Objections" "link" in the "region-main" "region"
    Then I should see "Objections: 2"
    And the page should meet accessibility standards
    When I click on "Work on the next one" "link"
    Then I should see "1 of 2 open for this question"
    And I should see "In steel it is 5900 m/s."
    And I set the field "Uphold" to "1"
    And the field "New mark" matches value "1"
    And I set the field "Reason, for the student" to "Right: the question does not name the medium."
    And I set the field "Save this text for other objections" to "1"
    And the page should meet accessibility standards
    And I press "Save and next"
    Then I should see "Decided. The student gets a message."
    And I should see "In water it is faster too."
    When I set the field "Insert a saved text" to "Right: the question does not name the medium."
    And I set the field "Reject" to "1"
    Then "New mark" "field" should not be visible
    And I press "Save and next"
    And I should see "Nothing here."
    And I log out
    And I am on the "Final exam" "local_examreview > review" page logged in as mia
    And I click on "Next question" "link"
    And I should see "Your objection was upheld"
    And I should see "Right: the question does not name the medium."
    And the page should meet accessibility standards
