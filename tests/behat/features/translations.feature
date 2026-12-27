@cms
Feature: Translating an article
  As a multilingual editor I want readers to get the right headline
  while translations are being written and revised.

  Background:
    Given an empty newsroom with News and Featured sections
    And a published article titled "City guide"

  Scenario: Add a translation without replacing the original
    When I save the "it" translation as "Guida alla città"
    Then the "it" translation should be titled "Guida alla città"
    And the saved title should be "City guide"

  Scenario: Revise just one translation
    Given an existing "it" translation titled "Guida"
    And an existing "fr" translation titled "Guide de la ville"
    When I save the "it" translation as "Guida alla città"
    Then the "it" translation should be titled "Guida alla città"
    And the "fr" translation should be titled "Guide de la ville"
    And the saved title should be "City guide"

  Scenario: Keep the translated headline when the source changes
    Given an existing "fr" translation titled "Guide de la ville"
    When I change the title to "Summer city guide"
    Then the saved title should be "Summer city guide"
    And the "fr" translation should be titled "Guide de la ville"

  Scenario: Fall back to an existing translation without creating a new one
    Given an existing "it" translation titled "Guida alla città"
    And the fallback language is "it"
    When a reader requests the article in "de"
    Then the reader should see the title "Guida alla città"
    And the article should have no "de" translation

  Scenario: Offer only the translations the reader can actually open
    Given an existing "en" translation titled "City guide"
    And an existing "fr" translation titled "Guide de la ville"
    When a reader opens the translation switcher on the English article
    Then the only language links should be "English" and "Français"
    And "Français" should link to this article in "fr"
