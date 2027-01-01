@local @local_examreview @javascript @accessibility
Feature: Correct a faulty question for everybody
  In order to treat everybody the same when a question was faulty
  As a teacher
  I need to see the effect, change all marks at once and take it back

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

  Scenario: Look at the effect, correct, and take it back
    Given I am on the "Final exam" "local_examreview > review" page logged in as alex
    And I click on "Correct a question" "link" in the "region-main" "region"
    And I should see "Average: 0 %. Answers: 2. Objections: 2."
    And the page should meet accessibility standards
    When I click on "Correct for everybody Question 2: Second" "link"
    And I set the field "Reason, for the student" to "The question does not name the medium."
    And I press "Show the effect"
    Then I should see "2 of 2"
    And the page should meet accessibility standards
    When I press "Correct now"
    Then I should see "The correction has started."
    When I run all adhoc tasks
    And I reload the page
    Then I should see "Marks: 2, changed: 2, not changed: 0."
    And I should see "Average: 100 %. Answers: 2. Objections: 2."
    When I press "Take back"
    And I click on "Take back" "button" in the "Take back" "dialogue"
    Then I should see "The correction is being taken back."
    When I run all adhoc tasks
    And I reload the page
    Then I should see "Average: 0 %. Answers: 2. Objections: 2."
    And I should see "Taken back"
