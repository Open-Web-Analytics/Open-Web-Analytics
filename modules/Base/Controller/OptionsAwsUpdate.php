<?php
namespace OWA\Module\Base\Controller;

/**
 * Saves the install's AWS page.
 */
class OptionsAwsUpdate extends OptionsUpdate {

    protected function returnAction() {

        return 'base.optionsAws';
    }
}
