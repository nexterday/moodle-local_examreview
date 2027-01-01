@local @local_examreview @javascript @accessibility
Feature: Set up and publish a review
  In order to let students look at their marked exam without loose ends
  As a teacher
  I need to be led from a ready-made setting to the published review

  Background:
    Given the following config values are set as admin:
      | enabled | 1 | local_examreview |
    And the following "courses" exist:
      | fullname           | shortname |
      | Biology & Genetics | BIO       |
    And the following "users" exist:
      | username | firstname | lastname |
      | alex     | Alex      | Weber    |
      | mia      | Mia       | Keller   |
    And the following "course enrolments" exist:
      | user | course | role           |
      | alex | BIO    | editingteacher |
      | mia  | BIO    | student        |
    And the following "activities" exist:
      | activity | name       | course | idnumber | preferredbehaviour |
      | quiz     | Final exam | BIO    | exam     | deferredfeedback   |
    And the following "question categories" exist:
      | contextlevel    | reference | name |
      | Activity module | exam      | Exam |
    And the following "questions" exist:
      | questioncategory | qtype     | name   | questiontext                       |
      | Exam             | truefalse | First  | Plants have cells with cell walls. |
      | Exam             | truefalse | Second | Humans have 48 chromosomes.        |
    And quiz "Final exam" contains the following questions:
      | question | page |
      | First    | 1    |
      | Second   | 1    |
    And user "mia" has attempted "Final exam" with responses:
      | slot | response |
      | 1    | True     |
      | 2    | False    |

  Scenario: From a ready-made setting to the published review
    Given I am on the "Final exam" "quiz activity" page logged in as alex
    When I navigate to "Exam review" in current page administration
    Then I should see "Choose a ready-made setting"
    And "Object to this question" "text" should be visible
    When I click on "View only" "text"
    Then I should see "\"View only\" is filled in below"
    And "Object to this question" "text" should not be visible
    When I press "Save"
    Then I should see "The quiz itself shows students their attempt"
    And I should see "Solve the red points"
    And "Publish" "button" should not exist
    When I press "Close it"
    Then I should see "Students can see their exam only through this review."
    And the page should meet accessibility standards
    When I press "Publish"
    Then I should see "Students who get a message now: 1."
    When I press "Publish"
    Then I should see "Published. The messages are on their way."
    And I should see "Students can look at their exam from"

  Scenario: Own dates for one person
    Given the following "local_examreview > reviews" exist:
      | quiz       |
      | Final exam |
    And I am on the "Final exam" "quiz activity" page logged in as alex
    And I navigate to "Exam review" in current page administration
    When I click on "Own dates" "link"
    Then I should see "Everybody has the general dates."
    When I set the field "Person" to "Mia Keller"
    And I set the field "Reason" to "Came back from hospital & rehab"
    And I press "Save"
    Then I should see "Mia Keller" in the ".examreview-row" "css_element"
    And I should see "Came back from hospital & rehab"
    When I click on "Delete Mia Keller" "button"
    Then I should see "Everybody has the general dates."
