<?php

namespace PSFS\base\types\traits\Form;

use PSFS\base\types\Form;
use PSFS\base\types\interfaces\FormType;

/**
 * @package PSFS\base\types\traits\Form
 */
trait FormSecurityTrait
{
    use FormCsrfFlowTrait;
    use FormCsrfStorageTrait;
    use FormCsrfSubmissionTrait;

    /**
     * Contract: provided by FormType implementations.
     */
    abstract public function getName();

    /**
     * Contract: provided by FormDataTrait.
     *
     * @param mixed $name
     * @param array $value
     * @return mixed
     */
    abstract public function add($name, array $value = []);

    /**
     * Contract: provided by FormValidatorTrait.
     *
     * @param mixed $field
     * @param mixed $key
     * @return array
     */
    abstract protected function checkFieldValidation($field, $key);

    /**
     * Contract: provided by FormValidatorTrait.
     *
     * @param mixed $field
     * @param mixed $error
     * @return mixed
     */
    abstract public function setError($field, $error = 'Validation error');

    /**
     * @var
     */
    protected $crfs;
    private $csrfSubmissionProcessed = false;

    /**
     * @return Form
     */
    private function genCrfsToken()
    {
        if (empty($this->fields)) {
            return $this;
        }

        [$tokenField, $tokenKeyField] = $this->resolveCsrfFieldNames();
        $formKey = $this->getCsrfFormKey();
        $storage = $this->purgeExpiredCsrfStorage($this->getCsrfStorage());

        $submittedToken = $this->extractSubmittedToken($tokenField);
        $submittedTokenKey = $this->extractSubmittedToken($tokenKeyField);
        $entry = ($this->isValidCsrfTokenKey($submittedTokenKey) && array_key_exists($submittedTokenKey, $storage))
            ? $storage[$submittedTokenKey]
            : null;
        $storedToken = is_array($entry) ? (string)($entry['token'] ?? '') : '';
        if ($this->isValidCsrfTokenValue($submittedToken)
            && $this->isStoredTokenEntryValid($entry, $formKey)
            && hash_equals($storedToken, $submittedToken)
        ) {
            // Keep the same token during POST build to preserve legacy form flow: build() -> hydrate() -> isValid().
            $this->crfs = $storedToken;
            $tokenKey = $submittedTokenKey;
        } else {
            $this->crfs = $this->generateRandomToken();
            $tokenKey = $this->generateTokenKey();
            $storage[$tokenKey] = $this->buildCsrfStorageEntry($this->crfs, $formKey);
            $this->setCsrfStorage($storage);
        }

        $this->add($tokenField, array(
            'type' => 'hidden',
            'value' => $this->crfs,
        ));
        $this->add($tokenKeyField, array(
            'type' => 'hidden',
            'value' => $tokenKey,
        ));

        return $this;
    }

    /**
     * @return bool
     */
    public function isValid()
    {
        $valid = true;
        $isPost = $this->isPostMethod();
        [$tokenField, $tokenKeyField] = $this->resolveCsrfFieldNames();
        if ($isPost && $this->csrfSubmissionProcessed) {
            $this->setError($tokenField, t('Invalid form'));
            return false;
        }
        // Check crfs token
        if (!$this->existsFormToken($tokenField)) {
            $this->setError($tokenField, t('Invalid form'));
            $valid = false;
        }
        // Validate all the fields
        if ($valid && !empty($this->fields)) {
            foreach ($this->fields as $key => &$field) {
                if ($key === $tokenField || $key === $tokenKeyField || $key === FormType::SEPARATOR) {
                    continue;
                }
                list($field, $valid) = $this->checkFieldValidation($field, $key);
            }
        }

        if ($isPost) {
            // A submitted token is single-use. Issue the next token now so a
            // re-rendered form can be submitted again after field errors.
            $this->csrfSubmissionProcessed = true;
            $this->genCrfsToken();
        }

        return $valid;
    }

    protected function isPostMethod(): bool
    {
        return $this->method === 'POST';
    }
}
