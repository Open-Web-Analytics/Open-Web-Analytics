<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/SettingsSingletonSnapshot.php';

use OWA\Module\Base\Classes\Mailer;
use PHPUnit\Framework\TestCase;

/**
 * The mailer settings reach PHPMailer: a new Mailer carries the configured
 * From, From name and SMTP transport, and with SMTP off none of the SMTP
 * settings is applied. Nothing is sent.
 */
final class MailerSettingsTest extends TestCase
{

    use SettingsSingletonSnapshot;

    protected function setUp(): void
    {

        $this->snapshotSettings();

        foreach ( [ 'mailer-use-smtp' => false, 'mailer-host' => '', 'mailer-port' => '',
            'mailer-smtpAuth' => false, 'mailer-username' => '', 'mailer-password' => '',
            'mailer-from' => 'owa@owatest.example.com', 'mailer-fromName' => 'Open Web Analytics' ] as $key => $value ) {

            \OWA\Core\CoreAPI::setSetting( 'base', $key, $value );
        }
    }

    protected function tearDown(): void
    {

        $this->restoreSettings();
    }

    /** @param array<string, mixed> $values */
    private function mailer( array $values ): \PHPMailer\PHPMailer\PHPMailer
    {

        foreach ( $values as $key => $value ) {

            \OWA\Core\CoreAPI::setSetting( 'base', $key, $value );
        }

        return ( new Mailer() )->mailer;
    }

    /**
     * @covers-setting base.mailer-from
     */
    public function testTheFromAddressIsTheConfiguredOne(): void
    {

        $this->assertSame( 'ops@example.test', $this->mailer( [ 'mailer-from' => 'ops@example.test' ] )->From );
        $this->assertSame( 'reports@example.test', $this->mailer( [ 'mailer-from' => 'reports@example.test' ] )->From );
    }

    /**
     * @covers-setting base.mailer-fromName
     */
    public function testTheFromNameIsTheConfiguredOne(): void
    {

        $this->assertSame( 'OWA Test', $this->mailer( [ 'mailer-fromName' => 'OWA Test' ] )->FromName );
        $this->assertSame( 'Analytics', $this->mailer( [ 'mailer-fromName' => 'Analytics' ] )->FromName );
    }

    /**
     * @covers-setting base.mailer-use-smtp
     */
    public function testSmtpOnSendsBySmtpAndOffAppliesNoSmtpSetting(): void
    {

        $smtp = [ 'mailer-host' => 'smtp.example.test', 'mailer-port' => 2525, 'mailer-smtpAuth' => true,
            'mailer-username' => 'relay-user', 'mailer-password' => 'relay-pass' ];

        $this->assertSame( 'smtp', $this->mailer( [ 'mailer-use-smtp' => true ] + $smtp )->Mailer );

        $off = $this->mailer( [ 'mailer-use-smtp' => false ] + $smtp );

        $this->assertSame( 'mail', $off->Mailer );
        $this->assertSame( 'localhost', $off->Host );
        $this->assertSame( 25, $off->Port );
        $this->assertFalse( $off->SMTPAuth );
        $this->assertSame( '', $off->Username );
        $this->assertSame( '', $off->Password );
    }

    /**
     * @covers-setting base.mailer-host
     */
    public function testTheHostIsTheConfiguredOne(): void
    {

        $this->assertSame( 'smtp.example.test',
            $this->mailer( [ 'mailer-use-smtp' => true, 'mailer-host' => 'smtp.example.test' ] )->Host );
        $this->assertSame( 'localhost', $this->mailer( [ 'mailer-use-smtp' => true, 'mailer-host' => '' ] )->Host );
    }

    /**
     * @covers-setting base.mailer-port
     */
    public function testThePortIsTheConfiguredOne(): void
    {

        $this->assertEquals( 2525, $this->mailer( [ 'mailer-use-smtp' => true, 'mailer-port' => 2525 ] )->Port );
        $this->assertSame( 25, $this->mailer( [ 'mailer-use-smtp' => true, 'mailer-port' => '' ] )->Port );
    }

    /**
     * @covers-setting base.mailer-smtpAuth
     */
    public function testSmtpAuthIsTheConfiguredValue(): void
    {

        $this->assertTrue( $this->mailer( [ 'mailer-use-smtp' => true, 'mailer-smtpAuth' => true ] )->SMTPAuth );
        $this->assertFalse( $this->mailer( [ 'mailer-use-smtp' => true, 'mailer-smtpAuth' => false ] )->SMTPAuth );
    }

    /**
     * @covers-setting base.mailer-username
     * @covers-setting base.mailer-password
     */
    public function testTheCredentialsApplyOnlyAsAPair(): void
    {

        $both = $this->mailer( [ 'mailer-use-smtp' => true, 'mailer-username' => 'relay-user',
            'mailer-password' => 'relay-pass' ] );

        $this->assertSame( 'relay-user', $both->Username );
        $this->assertSame( 'relay-pass', $both->Password );

        $noPassword = $this->mailer( [ 'mailer-use-smtp' => true, 'mailer-username' => 'relay-user',
            'mailer-password' => '' ] );

        $this->assertSame( '', $noPassword->Username );
        $this->assertSame( '', $noPassword->Password );

        $noUsername = $this->mailer( [ 'mailer-use-smtp' => true, 'mailer-username' => '',
            'mailer-password' => 'relay-pass' ] );

        $this->assertSame( '', $noUsername->Username );
        $this->assertSame( '', $noUsername->Password );
    }
}
