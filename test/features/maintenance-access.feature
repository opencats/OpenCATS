@security @maintenance-access
Feature: Maintenance access on an installed system

  Scenario Outline: HTTP maintenance revalidates the session and requires administrator access
    Given maintenance is attempted by "<account>"
    And the locked installation has an unresolved snapshot schema version
    When I submit maintenance at "<route>" with "<token>" CSRF protection
    Then maintenance should report "<result>"

    Examples:
      | account           | route                               | token   | result         |
      | administrator     | modules/install/ajax/maint.php     | valid   | completed      |
      | administrator     | ajax.php?f=install:maint            | valid   | completed      |
      | non-administrator | modules/install/ajax/maint.php     | valid   | No permission. |
      | downgraded        | ajax.php?f=install:maint            | valid   | No permission. |
      | anonymous         | modules/install/ajax/maint.php     | missing | not logged in  |
      | disabled          | modules/install/ajax/maint.php     | valid   | not logged in  |
      | deleted           | ajax.php?f=install:maint            | valid   | not logged in  |
      | missing           | modules/install/ajax/maint.php     | valid   | not logged in  |
      | forced-out        | ajax.php?f=install:maint            | valid   | not logged in  |
      | administrator     | modules/install/ajax/maint.php     | missing | Invalid request. |
      | administrator     | ajax.php?f=install:maint            | missing | Invalid request. |

  Scenario: Local CLI maintenance finalises the schema without signing in
    Given the locked installation has an unresolved snapshot schema version
    When I run maintenance from the local CLI without a session
    Then maintenance should report "completed"
