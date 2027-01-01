@local @local_examreview @javascript @accessibility
Feature: Object to a question
  In order to have a wrong mark corrected
  As a student
  I need to send an objection and see how it stands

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
    And the following "course enrolments" exist:
      | user | course | role           |
      | alex | PHY    | editingteacher |
      | mia  | PHY    | student        |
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
    And the following "local_examreview > reviews" exist:
      | quiz       | allowwhole |
      | Final exam | 1          |

  Scenario: Write, leave, come back, send and take back
    Given I am on the "Final exam" "local_examreview > review" page logged in as mia
    And I click on "Next question" "link"
    When I set the field "My answer was marked wrongly" to "1"
    And I set the field "Explain it in your own words" to "In steel it is 5900 m/s, <b>not</b> 340 & so on."
    And I wait until "not sent yet" "text" exists
    And the page should meet accessibility standards
    And I reload the page
    Then the field "Explain it in your own words" matches value "In steel it is 5900 m/s, <b>not</b> 340 & so on."
    When I press "Send objection"
    Then I should see "Your objection was sent. Receipt:"
    And I should see "Sound travels faster than light."
    And I should see "<b>not</b> 340 & so on." in the "[data-region=examreview-objection]" "css_element"
    And the page should meet accessibility standards
    When I press "Take it back"
    And I click on "Take it back" "button" in the "Take it back" "dialogue"
    Then I should see "Your objection was taken back."
    And I should see "You can change it and send it again."

  Scenario: All objections on one page, and one to the whole exam
    Given the following "local_examreview > objections" exist:
      | quiz       | user | slot | text         |
      | Final exam | mia  | 2    | It is right. |
    When I am on the "Final exam" "local_examreview > review" page logged in as mia
    And I click on "My objections (1)" "link"
    Then I should see "Question 2"
    And I should see "Receipt"
    When I click on "Object to the whole exam" "link"
    And I set the field "The total or the grade is wrong" to "1"
    And I set the field "Explain it in your own words" to "My total is 1, not 0."
    And I press "Send objection"
    Then I should see "Your objection was sent. Receipt:"
    And I should see "Whole exam"
    And the page should meet accessibility standards
