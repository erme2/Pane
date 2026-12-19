<?php

namespace App\Actions;

use App\Exceptions\SystemException;
use App\Exceptions\ValidationException;
use App\Helpers\ActionHelper;
use App\Stories\StoryPlot;
use App\Support\Maps\MemberScope;
use App\Support\Maps\ReportScope;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DeleteAction extends AbstractAction
{
    use ActionHelper;

    /**
     * @throws SystemException
     */
    public function exec(string $subject, StoryPlot $plot, mixed $key = null): StoryPlot
    {
        $mapper = $this->getMapper($subject);
        $model = $this->getModel($subject);
        $keyName = $model->getPrimaryKey($subject);

        if ($key === null || $key === '') {
            throw new SystemException('Key is required', Response::HTTP_BAD_REQUEST);
        } else {
            try {
                $errors = Validator::make(
                    [$keyName => $key],
                    $mapper->getValidationRules(false, true)
                )->errors();
                if ($errors->any()) {
                    throw new ValidationException($errors->toArray());
                } else {
                    $record = $this->scopedQuery($model, $plot, true)->find($key);
                    $scope = $this->memberScope($plot);
                    if ($record === null && $scope instanceof MemberScope && $scope->managesMembers()) {
                        // A member who only reads may still leave the list: their own row, and nobody else's (Pane#246).
                        $own = $this->scopedQuery($model, $plot, false)->find($key);
                        $record = $own !== null && $scope->isOwnRow($own) ? $own : null;
                    }
                    if ($scope instanceof ReportScope) {
                        $scope->assertCanDelete();
                    }
                    if ($record === null && $scope !== null) {
                        throw $scope->forbidden();
                    }
                    if ($record) {
                        $editorBefore = $scope instanceof MemberScope ? $scope->editorSnapshot($record) : null;
                        DB::transaction(function () use ($record, $scope, &$editorBefore): void {
                            if ($scope instanceof MemberScope) {
                                $editorBefore = $scope->lockList($editorBefore);
                                $scope->assertCanManageMembers('delete', $editorBefore['key'] ?? $scope->listKeyOf($record), $record);
                            }
                            $record->delete();
                            if ($scope instanceof MemberScope) {
                                $scope->assertKeptAnEditor($editorBefore);
                            }
                        });
                        $plot->setStatus(Response::HTTP_NO_CONTENT);
                    } else {
                        $plot->setStatus(Response::HTTP_NOT_FOUND);
                        $plot->data['message'] = "Record not found with {$model->getKeyName()}: $key";
                    }
                }
                // we need to catch ValidationException separately to rethrow it, so that it can be handled appropriately by the caller.
            } catch (ValidationException|SystemException $e) {
                throw $e;
            } catch (\Exception $e) {
                report($e);
                throw new SystemException('The record could not be deleted.');
            }
        }

        return $plot;
    }
}
