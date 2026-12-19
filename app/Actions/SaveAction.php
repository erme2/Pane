<?php

namespace App\Actions;

use App\Exceptions\RowVersionConflict;
use App\Exceptions\SystemException;
use App\Helpers\ActionHelper;
use App\Stories\StoryPlot;
use App\Support\Maps\MemberScope;
use App\Support\Maps\ReportScope;
use App\Support\RowEtag;
use Illuminate\Database\QueryException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Class SaveAction
 * This action will save every record in the plot->data array,
 * using the array keys to connect the data to the correct model.
 */
class SaveAction extends AbstractAction
{
    use ActionHelper;

    /**
     * A database error is logged, and the caller gets a fixed message (no SQL, table or column names).
     *
     * This action will save every record in the plot->data array,
     * using the array keys to connect the data to the correct model.
     *
     * @throws SystemException
     */
    public function exec(string $subject, StoryPlot $plot, mixed $key = null): StoryPlot
    {
        try {
            return $this->save($subject, $plot, $key);
        } catch (QueryException $e) {
            report($e);
            throw new SystemException('The record could not be saved.');
        }
    }

    /**
     * @throws QueryException
     * @throws SystemException
     */
    private function save(string $subject, StoryPlot $plot, mixed $key): StoryPlot
    {
        // no data no party
        if (empty($plot->requestData['data'])) {
            throw new SystemException('No data to save', Response::HTTP_NO_CONTENT);
        }
        $model = $this->getModel($subject);
        $mapper = $this->getMapper($subject);

        $scope = $this->memberScope($plot);
        $editorBefore = null;
        $expectedEtag = $this->isCreate($plot) ? null : RowEtag::expected($plot->options['if_match'] ?? null);

        // is it create or update?
        if ($this->isCreate($plot)) {
            $scope?->assertCanCreate($plot->requestData['data']);
            if ($scope instanceof MemberScope && $scope->keyIsPrimary) {
                $plot->requestData['data'] = $scope->withCreator($plot->requestData['data']);
            }
            $record = $model->newInstance();
        } else {
            $primaryKey = $model->getKeyName();
            $key = $key ?? $plot->requestData['data'][$primaryKey];
            if ($key === null || $key === '') {
                throw new SystemException('No primary key to update', Response::HTTP_BAD_REQUEST);
            }
            $record = $this->scopedQuery($model, $plot, true)->find($key);
            if ($record === null && $scope !== null) {
                // Same answer for a row that is missing and a row the user isn't a member of.
                throw $scope->forbidden();
            }
            $scope?->assertCanUpdate($plot->requestData['data'], $record?->{$scope->keyField});
            if ($scope instanceof MemberScope) {
                $editorBefore = $scope->editorSnapshot($record);
                $plot->requestData['data'] = $scope->withoutCreator($plot->requestData['data']);
            }
            if ($scope instanceof ReportScope && $record !== null) {
                $plot->requestData['data'] = $scope->onlyStatus($plot->requestData['data'], $record->getAttributes());
            }
        }
        $listBefore = $scope instanceof MemberScope && $record !== null ? $scope->listKeyOf($record) : null;
        if ($record) {
            $record = $mapper->fillModel($record, $plot->requestData['data']);
        } else {
            throw new SystemException('Record not found', Response::HTTP_NOT_FOUND);
        }

        try {
            $saved = DB::transaction(function () use ($record, $scope, $plot, $mapper, $expectedEtag, $listBefore, &$editorBefore): object {
                // The stale check reads the row again under a lock, so two writers cannot both pass it (Pane#285).
                if ($expectedEtag !== null) {
                    $current = $record->newQuery()->lockForUpdate()->find($record->getKey());
                    if ($current === null || RowEtag::of($mapper->extractFromModel($current)) !== $expectedEtag) {
                        throw new RowVersionConflict;
                    }
                }
                if ($scope instanceof MemberScope) {
                    $editorBefore = $scope->lockList($editorBefore);
                    // Only the list owner changes who is on the list (Pane#246), checked under the list's lock.
                    if ($this->isCreate($plot)) {
                        $scope->assertCanManageMembers('create', $scope->listKeyOf($record));
                    } else {
                        $listNow = $editorBefore['key'] ?? $listBefore;
                        $scope->assertCanManageMembers('update', $listNow);
                        if ((string) $scope->listKeyOf($record) !== (string) $listNow) {
                            $scope->assertCanManageMembers('update', $scope->listKeyOf($record));
                        }
                    }
                }
                $record->save();
                if ($scope instanceof MemberScope) {
                    $scope->assertKeptAnEditor($editorBefore);
                }
                // A user who starts a new row in a parent table (a new list) becomes its first member.
                if ($scope instanceof MemberScope && $scope->keyIsPrimary && $this->isCreate($plot)) {
                    $scope->addCreator($record->getKey());
                }

                // Body and ETag come from one read inside the transaction, so a later writer cannot pair its ETag with this body.
                $row = $mapper->extractFromModel($record);
                if (! $this->isCreate($plot)) {
                    $persisted = $record->newQuery()->find($record->getKey());
                    if ($persisted !== null) {
                        $row = $mapper->extractFromModel($persisted);
                    }
                }

                return $row;
            });
            $plot->data[] = $saved;
            if (! $this->isCreate($plot)) {
                $plot->options['etag'] = RowEtag::of($saved);
            }
        } catch (SystemException $e) {
            throw $e;
        } catch (\Exception $e) {
            report($e);
            throw new SystemException('The record could not be saved.');
        }

        return $plot;
    }
}
