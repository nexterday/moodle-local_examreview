@local @local_examreview @javascript @accessibility
Feature: Learn from mistakes
  In order to do better next time
  As a student
  I try wrong questions again before I look at the solution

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
      | quiz       | mode     | startwhen |
      | Final exam | learning | 1         |

  Scenario: Try again, note the reason, ask, and get an answer
    Given I am on the "Final exam" "local_examreview > review" page logged in as ben
    And I should see "0 of 2 settled"
    And the page should meet accessibility standards
    When I press "Try again"
    And I click on "True" "radio" in the ".examreview-try" "css_element"
    And I press "Check"
    Then I should see "Solved on a second try"
    And I should see "1 of 2 settled"
    And the page should meet accessibility standards
    When I follow "Next open question"
    And I press "Show me"
    And I set the field "I misread it" to "1"
    And I set the field "Note to myself" to "Look at the medium first"
    And I press "Save changes"
    Then the field "Note to myself" matches value "Look at the medium first"
    When I set the field "What is not clear?" to "In which medium?"
    And I press "Send question"
    Then I should see "Your question was sent."
    When I follow "My open points"
    Then I should see "Look at the medium first"
    And the page should meet accessibility standards
    When I am on the "Final exam" "local_examreview > review" page logged in as alex
    And I follow "Class"
    Then I should see "In which medium?"
    And I should not see "Look at the medium first"
    And I should not see "Ben" in the "region-main" "region"
    And the page should meet accessibility standards
    When I set the field "One answer for everybody who has asked" to "In air."
    And I press "Send answer"
    Then I should see "Sent to 1 students."
    When I am on the "Final exam" "local_examreview > review" page logged in as ben
    And I click on ".examreview-q:nth-child(2)" "css_element"
    Then I should see "In air."

  Scenario: Set up a learning review
    Given the following "activities" exist:
      | activity | name    | course | idnumber | timeclose     |
      | quiz     | Warm-up | PHY    | warmup   | ##yesterday## |
    And I am on the "Warm-up" "local_examreview > review" page logged in as alex
    And I should see "1. Dates and place"
    When I set the field "Kind of review" to "Learning review of a practice test"
    Then I should see "Rules for practising"
    And I should not see "1. Dates and place"
    And I should not see "What a student sees"
    When I set the field "Second tries for each question" to "3"
    And I press "Save"
    And I press "Publish"
    And I press "Publish"
    Then I should see "Nothing to do. Students can practise."
    And I should not see "1. Dates and place"
    And the field "Second tries for each question" matches value "3"
    When I set the field "Second tries for each question" to "1"
    And I press "Save"
    Then the field "Second tries for each question" matches value "1"
    And the page should meet accessibility standards
