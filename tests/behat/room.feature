@local @local_examreview @javascript @accessibility
Feature: Review in a room
  In order to let students look at their exam under supervision
  As a teacher
  I need times with places and a code of the room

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

  Scenario: Times, booking and the list of the supervisor
    Given the following "local_examreview > reviews" exist:
      | quiz       | usebooking | timeopen |
      | Final exam | 1          | ##now##  |
    When I am on the "Final exam" "local_examreview > room" page logged in as alex
    Then I should see "No times yet."
    When I set the following fields to these values:
      | Places         | 1    |
      | Times in a row | 2    |
      | Room           | F 30 |
    And I press "Save"
    Then I should see "places taken: 0 of 1"
    And the page should meet accessibility standards
    When I am on the "Final exam" "quiz activity" page logged in as mia
    And I click on "Choose a time" "link"
    Then I should see "Free places: 1"
    And the page should meet accessibility standards
    When I click on "Book" "button" in the ".examreview-row" "css_element"
    Then I should see "Booked. You get a message with the details."
    And I should see "Your time starts on"
    And I should see "F 30"
    And I should not see "Plants have cells with cell walls."
    When I am on the "Final exam" "local_examreview > room" page logged in as alex
    Then I should see "places taken: 1 of 1"
    And I should see "Mia Keller"
    And I should see "Has not looked yet"
    When I click on "Delete" "button" in the ".examreview-main" "css_element"
    And I click on "Delete" "button" in the "Delete" "dialogue"
    Then I should not see "Mia Keller"

  Scenario: The exam opens with the code of the room
    Given the following "local_examreview > reviews" exist:
      | quiz       | usecode | roomcode |
      | Final exam | 1       | K7P3XM   |
    When I am on the "Final exam" "quiz activity" page logged in as mia
    And I click on "Enter the code" "link"
    Then I should not see "Plants have cells with cell walls."
    When I set the field "Code of the room" to "aaaaaa"
    And I press "Show my exam"
    Then I should see "This is not the code of the room."
    When I set the field "Code of the room" to "k7p 3xm"
    And I press "Show my exam"
    Then I should see "Plants have cells with cell walls."
    When I am on the "Final exam" "local_examreview > room" page logged in as alex
    Then I should see "K7P 3XM"
    And I should see "Mia Keller"
    When I press "Make a new code"
    Then I should not see "K7P 3XM"
    And I am on the "Final exam" "local_examreview > review" page logged in as mia
    And I should see "Enter the code of the room"
