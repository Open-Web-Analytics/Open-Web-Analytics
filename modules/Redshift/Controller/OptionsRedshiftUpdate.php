<?php
namespace OWA\Module\Redshift\Controller;

/** Saves the Redshift page. */
class OptionsRedshiftUpdate extends \OWA\Module\Base\Controller\OptionsUpdate {

    protected function returnAction() {

        return 'redshift.optionsRedshift';
    }

    protected function allowedModule() {

        return 'redshift';
    }
}
