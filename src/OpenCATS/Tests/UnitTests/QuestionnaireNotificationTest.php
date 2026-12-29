<?php

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/../Support/AuthorizationTestCase.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class QuestionnaireNotificationTest extends AuthorizationTestCase
{
    public function testSavingAnswersDoesNotSendACandidateOwnershipNotification(): void
    {
        self::assertTrue(class_alias(QuestionnaireMailerSpy::class, 'Mailer'));
        require_once LEGACY_ROOT . '/lib/Questionnaire.php';

        $candidate = array(
            'candidateID' => 7, 'firstName' => 'Career', 'lastName' => 'Applicant',
            'email1' => 'applicant@example.invalid', 'owner' => 10
        ) + array_fill_keys(array(
            'middleName', 'email2', 'phoneHome', 'phoneCell', 'phoneWork', 'address',
            'address2', 'city', 'state', 'zip', 'dateAvailable', 'currentEmployer',
            'currentPay', 'desiredPay', 'webSite', 'bestTimeToCall'
        ), '');
        $this->db->method('getAssoc')->willReturnCallback(fn($sql) =>
            str_contains($sql, 'career_portal_questionnaire')
                ? array('questionnaireID' => 1, 'title' => 'Screening', 'description' => 'Application')
                : $candidate
        );
        $this->db->method('getAllAssoc')->willReturn(array(array(
            'questionID' => 2, 'questionType' => QUESTIONNAIRE_QUESTION_TYPE_SELECT,
            'questionText' => 'How did you hear about us?', 'questionPosition' => 1,
            'minimumLength' => 0, 'maximumLength' => 0, 'answerID' => 3, 'answerPosition' => 1,
            'answerText' => 'A colleague', 'actionSource' => 'Referral', 'actionNotes' => '',
            'actionKeySkills' => '', 'actionIsHot' => 0, 'actionIsActive' => 1, 'actionCanRelocate' => 0
        )));

        $result = (new Questionnaire())->doActions(1, 7, array('questionnaire1Question2' => '3'));

        self::assertTrue($result);
        self::assertSame(0, QuestionnaireMailerSpy::$calls);
        $writes = preg_replace('/\s+/', ' ', implode("\n", $this->queries));
        self::assertStringContainsString('INSERT INTO career_portal_questionnaire_history', $writes);
        self::assertStringContainsString("'How did you hear about us?', 'A colleague'", $writes);
        self::assertStringContainsString('UPDATE candidate SET', $writes);
        self::assertStringContainsString("email1 = 'applicant@example.invalid'", $writes);
        self::assertStringContainsString("source = 'Referral'", $writes);
        self::assertStringContainsString('owner = 10,', $writes);
        self::assertStringContainsString('WHERE candidate_id = 7', $writes);
    }
}

final class QuestionnaireMailerSpy
{
    public static int $calls = 0;

    public function sendToOne(...$args): void
    {
        ++self::$calls;
    }
}
