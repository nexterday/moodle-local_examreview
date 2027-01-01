@local @local_examreview @javascript @accessibility
Feature: Look at a marked exam
  In order to understand my mark
  As a student
  I need to see my marked exam while the review is open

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

  Scenario: Questions, lost marks and the way through the exam
    Given the following "local_examreview > reviews" exist:
      | quiz       |
      | Final exam |
    When I am on the "Final exam" "quiz activity" page logged in as mia
    Then I should see "Your marked exam is open"
    When I click on "Look at my exam" "link"
    Then I should see "Force is mass times acceleration."
    And I should see "1 of 2"
    And I should see "left" in the "[data-region=examreview-time]" "css_element"
    And the page should meet accessibility standards
    When I click on "Next question" "link"
    Then I should see "Sound travels faster than light."
    When I click on "Lost marks only" "link"
    Then I should see "1 of 1"
    And I should see "Sound travels faster than light."
    When I click on "Show all questions" "link"
    Then I should see "2 of 2"

  Scenario: Before the start the page says when it opens
    Given the following "local_examreview > reviews" exist:
      | quiz       | timeopen      | timeclose      | instructions            |
      | Final exam | ##tomorrow 9:00## | ##+3 days 9:00## | Ask at the front desk. |
    When I am on the "Final exam" "quiz activity" page logged in as mia
    And I click on "Dates and details" "link"
    Then I should see "You can look at your exam from"
    And I should see "Ask at the front desk."
    And I should not see "Force is mass times acceleration."

  Scenario: The time ends while the page is open
    Given the following "local_examreview > reviews" exist:
      | quiz       | timeclose       |
      | Final exam | ##+25 seconds## |
    When I am on the "Final exam" "local_examreview > review" page logged in as mia
    And I wait "26" seconds
    Then I should see "Your time has ended"
    And I should not see "Force is mass times acceleration."
