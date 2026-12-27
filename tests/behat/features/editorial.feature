@cms
Feature: Editing the newsroom
  As an editor I want to publish stories and feature them in another section
  without maintaining a second copy.

  Background:
    Given an empty newsroom with News and Featured sections

  Scenario: Save an article for review
    When I save a draft titled "Café reopening" with the body "Open on Saturday at 10."
    Then the article should be a draft
    And the saved title should be "Café reopening"
    And the saved body should be "Open on Saturday at 10."

  Scenario: Publish a reviewed draft
    Given a draft titled "New opening hours"
    And the article should be a draft
    When I publish the article
    Then the article should be published
    And News should list only "New opening hours"

  Scenario: Withdraw an announcement without losing the headline
    Given a published article titled "Weekend closure"
    When I withdraw the article
    Then the article should be unpublished
    And the saved title should be "Weekend closure"

  Scenario: Correct a headline once in both sections
    Given a published article titled "Friday concert"
    And the article is featured
    When I change the title to "Saturday concert"
    Then News should list only "Saturday concert"
    And Featured should list only "Saturday concert"

  Scenario: End a promotion without removing the original
    Given a published article titled "Spring market"
    And the article is featured
    When I remove the article from Featured
    Then Featured should be empty
    And News should list only "Spring market"
    And the article should be published
