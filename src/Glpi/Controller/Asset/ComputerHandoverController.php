<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

namespace Glpi\Controller\Asset;

use Computer;
use ComputerModel;
use Entity;
use Glpi\Asset\ComputerHandoverDocument;
use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Location;
use Session;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use User;

final class ComputerHandoverController extends AbstractController
{
    #[Route('/Computer/Handover', name: 'glpi_computer_handover', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        if (!Computer::canView()) {
            throw new AccessDeniedHttpException();
        }

        $computers = [];
        $computer_ids = [];
        $recipient_name = '';
        $error_message = '';

        if ($request->isMethod(Request::METHOD_POST)) {
            $action = $request->request->getString('action');
            if (!in_array($action, ['preview', 'export'], true)) {
                throw new BadRequestHttpException();
            }

            $computer_ids = $this->validateComputerIds($request->request->all('computer_ids'));
            $recipient_name = trim($request->request->getString('recipient_name'));
            if (mb_strlen($recipient_name) > 255) {
                throw new BadRequestHttpException('The recipient name cannot exceed 255 characters.');
            }

            if ($computer_ids === []) {
                $error_message = __('Vui lòng chọn ít nhất một máy tính.');
            } else {
                $computers = $this->loadComputers($computer_ids);
                if ($action === 'export') {
                    return $this->exportDocument($computers, $recipient_name);
                }
            }
        }

        return $this->render('pages/assets/computer_handover.html.twig', [
            'computer_ids' => $computer_ids,
            'computers' => $computers,
            'error_message' => $error_message,
            'recipient_name' => $recipient_name,
            'sender_name' => $this->getCurrentSenderName(),
        ]);
    }

    /**
     * @param array<mixed> $raw_ids
     *
     * @return list<int>
     */
    private function validateComputerIds(array $raw_ids): array
    {
        $computer_ids = [];
        foreach ($raw_ids as $raw_id) {
            if (!is_scalar($raw_id)) {
                throw new BadRequestHttpException('Computer identifiers must be integers.');
            }

            $computer_id = filter_var($raw_id, FILTER_VALIDATE_INT);
            if ($computer_id === false || $computer_id < 1) {
                throw new BadRequestHttpException('Computer identifiers must be positive integers.');
            }

            $computer_ids[$computer_id] = $computer_id;
        }

        return array_values($computer_ids);
    }

    /**
     * @param list<int> $computer_ids
     *
     * @return list<array{
     *     id: int,
     *     description: string,
     *     unit: string,
     *     quantity: int,
     *     department: string,
     *     note: string
     * }>
     */
    private function loadComputers(array $computer_ids): array
    {
        $computers = [];
        foreach ($computer_ids as $computer_id) {
            $computer = new Computer();
            if (!$computer->getFromDB($computer_id) || !empty($computer->fields['is_deleted'])) {
                throw new NotFoundHttpException();
            }
            if (!$computer->can($computer_id, READ)) {
                throw new AccessDeniedHttpException();
            }

            $model = ComputerModel::getById((int) ($computer->fields['computermodels_id'] ?? 0));
            $model_name = $model instanceof ComputerModel ? $model->getFriendlyName() : '';
            $computer_name = trim((string) ($computer->fields['name'] ?? ''));
            $serial = trim((string) ($computer->fields['serial'] ?? ''));

            $description_parts = array_values(array_unique(array_filter([$model_name, $computer_name])));
            $description = implode(' / ', $description_parts);
            if ($serial !== '') {
                $description .= ($description !== '' ? ' ' : '') . '(' . $serial . ')';
            }
            if ($description === '') {
                $description = sprintf('%s #%d', Computer::getTypeName(1), $computer_id);
            }

            $entity = Entity::getById((int) ($computer->fields['entities_id'] ?? 0));
            $department = $entity instanceof Entity && (int) $entity->getID() > 0
                ? $entity->getFriendlyName()
                : '';
            if ($department === '') {
                $location = Location::getById((int) ($computer->fields['locations_id'] ?? 0));
                $department = $location instanceof Location ? $location->getFriendlyName() : '';
            }

            $computers[] = [
                'id' => $computer_id,
                'description' => $description,
                'unit' => 'Bộ',
                'quantity' => 1,
                'department' => $department,
                'note' => trim((string) ($computer->fields['otherserial'] ?? '')),
            ];
        }

        return $computers;
    }

    /**
     * @param list<array{
     *     id: int,
     *     description: string,
     *     unit: string,
     *     quantity: int,
     *     department: string,
     *     note: string
     * }> $computers
     */
    private function exportDocument(array $computers, string $recipient_name): BinaryFileResponse
    {
        $document_generator = new ComputerHandoverDocument();
        $document_path = $document_generator->generate(
            array_map(
                static fn(array $computer): array => [
                    'description' => $computer['description'],
                    'unit' => $computer['unit'],
                    'quantity' => $computer['quantity'],
                    'department' => $computer['department'],
                    'note' => $computer['note'],
                ],
                $computers
            ),
            $this->getCurrentSenderName(),
            $recipient_name
        );

        $filename = 'Bien-ban-giao-nhan-' . date('Y-m-d') . '.docx';
        $response = new BinaryFileResponse($document_path);
        $response->headers->set(
            'Content-Disposition',
            HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename)
        );
        $response->headers->set(
            'Content-Type',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        );
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->deleteFileAfterSend(true);

        return $response;
    }

    private function getCurrentSenderName(): string
    {
        $user_id = (int) Session::getLoginUserID();
        $user = $user_id > 0 ? User::getById($user_id) : false;

        return $user instanceof User ? $user->getFriendlyName() : '';
    }
}
