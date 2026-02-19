<?php

/**
 * @file plugins/blocks/KeywordCloud/KeywordCloudBlockPlugin.inc.php
 *
 * Copyright (c) 2014-2018 Simon Fraser University
 * Copyright (c) 2003-2018 John Willinsky
 * Distributed under the GNU GPL v2. For full terms see the file docs/COPYING.
 *
 * @class KeywordCloudBlockPlugin
 * @ingroup plugins_blocks_Keywordcloud
 *
 * @brief Class for KeywordCloud block plugin
 */

define('KEYWORD_BLOCK_MAX_ITEMS', 50);
define('KEYWORD_BLOCK_CACHE_DAYS', 2);
define('ONE_DAY_SECONDS', 60 * 60 * 24);
define('TWO_DAYS_SECONDS', ONE_DAY_SECONDS * KEYWORD_BLOCK_CACHE_DAYS);
define('KEYWORD_BLOCK_LOCK_WAIT_MICROSECONDS', 250000);
define('KEYWORD_BLOCK_LOCK_POLL_INTERVAL_MICROSECONDS', 100000);
define('KEYWORD_BLOCK_LOCK_MAX_WAIT_MICROSECONDS', 2000000);

import('lib.pkp.classes.plugins.BlockPlugin');
import('classes.submission.SubmissionDAO');

class KeywordCloudBlockPlugin extends BlockPlugin
{
    public function getContextSpecificPluginSettingsFile()
    {
        return $this->getPluginPath() . '/settings.xml';
    }

    public function getDisplayName()
    {
        return __('plugins.block.keywordCloud.displayName');
    }

    public function cacheDismiss()
    {
        return null;
    }

    public function getDescription()
    {
        return __('plugins.block.keywordCloud.description');
    }

    public function getContents($templateMgr, $request = null)
    {
        $context = $request->getContext();
        if (!$context) {
            return '';
        }

        $locale = AppLocale::getLocale();
        $primaryLocale = AppLocale::getPrimaryLocale();

        $keywords = $this->getCachedKeywords($context, $locale);
        if ($keywords == '[]') {
            $keywords = $this->getCachedKeywords($context, $primaryLocale);
        }

        $templateMgr->addJavaScript('d3', 'https://d3js.org/d3.v4.js');
        $templateMgr->addJavaScript('d3-cloud', 'https://cdn.jsdelivr.net/gh/holtzy/D3-graph-gallery@master/LIB/d3.layout.cloud.js');

        $templateMgr->assign('keywords', $keywords);
        return parent::getContents($templateMgr, $request);
    }

    private function getCachedKeywords($context, $locale)
    {
        $cacheManager = CacheManager::getManager();
        $cache = $cacheManager->getFileCache(
            $context->getId(),
            'keywords_' . $locale,
            [$this, 'cacheDismiss']
        );
        
        $keywords = $cache->getContents();
        $cacheAge = $this->getCacheAge($cache);
        $hasKeywords = ($keywords && $keywords !== '[]');

        // Fast path: fresh cache.
        if ($hasKeywords && $cacheAge < TWO_DAYS_SECONDS) {
            return $keywords;
        }
        // Prevent cache stampede: only one request may rebuild.
        $lockHandle = $this->acquireRebuildLock($context->getId(), $locale);
        if (!$hasKeywords && $lockHandle !== false) {
            error_log(sprintf(
                '[KeywordCloud] cache miss + get lock contextId=%d locale=%s',
                (int) $context->getId(),
                (string) $locale
            ));
        }
        if ($lockHandle === false) {
            // Another request is rebuilding; serve stale data if available.
            if ($hasKeywords) {
                return $keywords;
            }

            error_log(sprintf(
                '[KeywordCloud] cache miss + waiting contextId=%d locale=%s',
                (int) $context->getId(),
                (string) $locale
            ));

            // Cold start: wait briefly for builder request to finish.
            return $this->waitForKeywordsCache($cacheManager, $context->getId(), $locale);
        }

        try {
            // Double-check after lock, another process may have refreshed.
            $keywords = $cache->getContents();
            $cacheAge = $this->getCacheAge($cache);
            $hasKeywords = ($keywords && $keywords !== '[]');

            if ($hasKeywords && $cacheAge < TWO_DAYS_SECONDS) {
                return $keywords;
            }

            $rebuiltKeywords = $this->getContextKeywords($context->getId(), $locale);
            $cache->setEntireCache($rebuiltKeywords);
            return $rebuiltKeywords;
        } finally {
            $this->releaseRebuildLock($lockHandle);
        }
    }

    private function getCacheAge($cache)
    {
        $cacheTime = $cache->getCacheTime();
        if (!$cacheTime) {
            return PHP_INT_MAX;
        }

        return time() - $cacheTime;
    }

    private function acquireRebuildLock($contextId, $locale)
    {
        $lockPath = CacheManager::getFileCachePath() . DIRECTORY_SEPARATOR .
            'keywords_' . $contextId . '_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $locale) . '.lock';
        $lockHandle = @fopen($lockPath, 'c');

        if ($lockHandle === false) {
            return false;
        }

        if (!@flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            return false;
        }

        return $lockHandle;
    }

    private function waitForKeywordsCache($cacheManager, $contextId, $locale)
    {
        usleep(KEYWORD_BLOCK_LOCK_WAIT_MICROSECONDS);

        $waitedMicroseconds = KEYWORD_BLOCK_LOCK_WAIT_MICROSECONDS;
        while ($waitedMicroseconds <= KEYWORD_BLOCK_LOCK_MAX_WAIT_MICROSECONDS) {
            $retryCache = $cacheManager->getFileCache(
                $contextId,
                'keywords_' . $locale,
                [$this, 'cacheDismiss']
            );
            $retryKeywords = $retryCache->getContents();
            if ($retryKeywords && $retryKeywords !== '[]') {
                return $retryKeywords;
            }

            usleep(KEYWORD_BLOCK_LOCK_POLL_INTERVAL_MICROSECONDS);
            $waitedMicroseconds += KEYWORD_BLOCK_LOCK_POLL_INTERVAL_MICROSECONDS;
        }

        return '[]';
    }

    private function releaseRebuildLock($lockHandle)
    {
        if (!$lockHandle) {
            return;
        }

        @flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }

    private function getContextKeywords($contextId, $locale)
    {
        $submissionKeywordDao = DAORegistry::getDAO('SubmissionKeywordDAO');
        $query = "SELECT LOWER(TRIM(cves.setting_value)) AS keyword_text, COUNT(DISTINCT cv.assoc_id) AS keyword_count
            FROM controlled_vocabs cv
            INNER JOIN controlled_vocab_entries cve ON (cve.controlled_vocab_id = cv.controlled_vocab_id)
            INNER JOIN controlled_vocab_entry_settings cves ON (cves.controlled_vocab_entry_id = cve.controlled_vocab_entry_id)
            INNER JOIN publications p ON (p.publication_id = cv.assoc_id)
            INNER JOIN submissions s ON (s.submission_id = p.submission_id)
            WHERE cv.symbolic = ?
                AND cv.assoc_type = ?
                AND cves.setting_name = ?
                AND cves.locale = ?
                AND s.context_id = ?
                AND s.status = ?
                AND TRIM(cves.setting_value) <> ''
            GROUP BY LOWER(TRIM(cves.setting_value))
            ORDER BY keyword_count DESC, keyword_text ASC";
        $params = array(
            'submissionKeyword',
            ASSOC_TYPE_PUBLICATION,
            'submissionKeyword',
            $locale,
            (int) $contextId,
            STATUS_PUBLISHED
        );

        $keywords = array();
        import('lib.pkp.classes.db.DBResultRange');
        $rangeInfo = new DBResultRange(KEYWORD_BLOCK_MAX_ITEMS, 0);
        $dbResult = $submissionKeywordDao->retrieveRange($query, $params, $rangeInfo);
        foreach ($dbResult as $row) {
            $keyword = new stdClass();
            $keyword->text = mb_convert_encoding((string) $row->keyword_text, 'UTF-8', 'UTF-8');
            $keyword->size = (int) $row->keyword_count;
            $keywords[] = $keyword;
        }

        return json_encode($keywords);
    }
}
