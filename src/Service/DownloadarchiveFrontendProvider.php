<?php

declare(strict_types=1);

namespace Coffeincode\ContaoDownloadarchiveBundle\Service;

use Coffeincode\ContaoDownloadarchiveBundle\Model\DownloadarchiveModel;
use Coffeincode\ContaoDownloadarchiveBundle\Model\DownloadarchiveitemModel;
use Contao\Config;
use Contao\ContentModel;
use Contao\CoreBundle\Exception\PageNotFoundException;
use Contao\CoreBundle\Exception\ResponseException;
use Contao\CoreBundle\Filesystem\FileDownloadHelper;
use Contao\CoreBundle\Filesystem\FilesystemItem;
use Contao\CoreBundle\Filesystem\PublicUri\ContentDispositionOption;
use Contao\CoreBundle\Filesystem\VirtualFilesystemInterface;
use Contao\CoreBundle\File\Metadata;
use Contao\CoreBundle\Image\Studio\Studio;
use Contao\CoreBundle\Twig\FragmentTemplate;
use Contao\Environment;
use Contao\FilesModel;
use Contao\Input;
use Contao\Pagination;
use Contao\StringUtil;
use Contao\System;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadarchiveFrontendProvider{
    public function __construct(
        private readonly HumanReadableFilesizeProvider $humanReadableFilesizeProvider,
        private readonly Security $security,
        private readonly FileDownloadHelper $fileDownloadHelper,
        private readonly RequestStack $requestStack,
        #[Autowire(service: 'contao.filesystem.virtual.files')]
        private readonly VirtualFilesystemInterface $filesStorage,
        #[Autowire('%contao.upload_path%')]
        private readonly string $uploadPath,
    ){

    }

    /**
     * Sends the file if the request is a download request of this element or
     * module and the file is one of its items.
     */
    public function handleDownload(Request $request, int $modelId, string $contextType, array $items): void
    {
        if (!$this->fileDownloadHelper->isDownloadRequest($request)) {
            return;
        }

        $downloadContext = $contextType . '_' . $modelId;
        $paths = array_column($items, 'storagePath');

        $response = $this->fileDownloadHelper->handle(
            $request,
            $this->filesStorage,
            static function (FilesystemItem $item, array $context) use ($downloadContext, $paths): Response|null {
                // Do not handle downloads of other elements on the same page
                if (($context['downloadarchive'] ?? null) !== $downloadContext) {
                    return new Response('', Response::HTTP_NO_CONTENT);
                }

                if (!\in_array($item->getPath(), $paths, true)) {
                    return new Response('The resource can not be accessed anymore.', Response::HTTP_GONE);
                }

                return null;
            },
        );

        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse || !$response->isSuccessful()) {
            throw new ResponseException($response);
        }
    }

    public function getItemsForTemplate(int $modelId, array $archiveIds,string $downloadSorting, int $downloadNumberOfItems, int $perPage, string $contextType = 'content'): array
    {
        $items = [];
        $archives = [];
        if (count($archiveIds)!=0) {
            foreach ($archiveIds as $archiveId) {

                $tmpModel= DownloadarchiveModel::findPublishedById($archiveId);
                if ($tmpModel !== null) {
                    $archives[] =$tmpModel->id;
                }
            }
        }


        if ($archives !== []) {

            $arrOptions = [];

            if ($downloadNumberOfItems != 0) {
                $arrOptions = ['order' => $downloadSorting, 'limit' => $downloadNumberOfItems];
            } else {
                $arrOptions = ['order' => $downloadSorting];
            }

            $maxAmount = DownloadarchiveitemModel::countPublishedByPids($archives);

            if ($perPage > 0 && $perPage<$maxAmount) {

                $total = $downloadNumberOfItems != 0 ? $downloadNumberOfItems : $maxAmount;
                if ($total > $maxAmount) {
                    $total = $maxAmount;
                }

                $param = 'page_n' . $modelId;
                $page = (int)(Input::get($param) ?? 1);

                if ($page < 1 || $page > max(ceil($total / $perPage), 1)) {
                    throw new PageNotFoundException('Page not found: ' . Environment::get('uri'));
                } else if ($page == intval(ceil($total / $perPage))) {
                    //in this case only total  % perpage is left to display as we are on the last page
                    $arrOptions['limit'] = $total % $perPage;
                } else {
                    $arrOptions['limit'] = $perPage;
                }

                $offset = ($page - 1) * $perPage;
                $arrOptions['offset'] = $offset;
                $pagination = new Pagination($total, $perPage, Config::get('maxPaginationLinks'), $param);
                /// leave the addition to the template in the controller, here only the object is created!
                /// $template->set('pagination', $pagination->generate("\n  "));
            }
            else  $pagination = new Pagination(0,0, Config::get('maxPaginationLinks'),"1");

            $collection = DownloadarchiveitemModel::findPublishedByPids($archives, $arrOptions);

            if ($collection !== null) {

                //todo: change to dependency injection
                /** @var Studio $studio */
                $studio = System::getContainer()->get('contao.image.studio');
                $projectDir = System::getContainer()->getParameter('kernel.project_dir');

                foreach ($collection as $item) {

                    if ($item->protected){
                        $groups = StringUtil::deserialize($item->groups, true);
                        if(! $this->security->isGranted(ContaoCorePermissions::MEMBER_IN_GROUPS, $groups)){

                            continue;
                        }
                    }
                    if ($item->guests && $this->security->getUser()) {
                        continue;
                    }


                    $figure = null;
                    $fileModel = FilesModel::findByUuid($item->singleSRC);

                    // Skip items whose file was deleted or is missing on disk
                    if (null === $fileModel || !is_file($projectDir . '/' . $fileModel->path)) {
                        continue;
                    }

                    $filePath = $fileModel->path;
                    $fileName = $fileModel->name;
                    $downloadHref = null;
                    $storagePath = Path::makeRelative($filePath, $this->uploadPath);
                    $href = $this->generateDownloadUrl($storagePath, $fileName, $contextType . '_' . $modelId);

                    if ($item->addImage) {
                       //create figure and decide wether to use lightbox or not
                        $figure=$studio->createFigureBuilder()
                            ->from($item->imgSRC)
                            ->setSize($item->size)
                            ->enableLightbox($item->useImage==1?true:false)
                            ->setLinkHref($item->useImage==2?$href:null)
                            ->setMetadata(new Metadata([
                                Metadata::VALUE_ALT => $item->alt,
                                Metadata::VALUE_CAPTION => $item->caption,
                            ]))
                            ->buildIfResourceExists();
                    }




                    // get metadata from file
                    $filesizeBytes = (int) filesize($projectDir . '/' . $filePath);
                    $filesize = $this->humanReadableFilesizeProvider->getHumanReadableFilesize(strval($filesizeBytes), 2);


                    $items[] = [
                        'id' => $item->id,
                        'title' => $item->title,
                        'description' => $item->description,
                        'singleSRC' => $item->singleSRC,
                        'filePath' => $filePath,
                        'filesize' => $filesize,
                        'filesizeBytes' => $filesizeBytes,
                        'fileDate' => $item->tstamp,
                        'fileName' => $fileName,
                        'storagePath' => $storagePath,
                        'extension' => $fileModel->extension,
                        'downloadHref' => $downloadHref,
                        'href' => $href,
                        'addImage' => (bool)$item->addImage,
                        'imgSRC' => $item->imgSRC,
                        'useImage' => $item->useImage,
                        'alt' => $item->alt,
                        'caption' => $item->caption,
                        'size' => $item->size,
                        'floating' => $item->floating,
                        'figure' => $figure,
                        'floatClass' => ($item->floating === 'left' ? ' float_left' : ($item->floating === 'right' ? ' float_right' : '')),
                    ];
                }

            }
           //die();
        }else
        {
            return [[], []];
        }
        return [$items,$pagination];
    }

    /**
     * Like the Contao downloads element: a public URI if the storage provides
     * one, otherwise a signed URL that is handled by handleDownload(). This also
     * works for files in protected folders.
     */
    private function generateDownloadUrl(string $storagePath, string $fileName, string $downloadContext): string
    {
        if ($publicUri = $this->filesStorage->generatePublicUri($storagePath, new ContentDispositionOption(false))) {
            return (string) $publicUri;
        }

        $url = $this->requestStack->getCurrentRequest()?->getUri() ?? Environment::get('uri');

        return $this->fileDownloadHelper->generateDownloadUrl($url, $storagePath, $fileName, ['downloadarchive' => $downloadContext]);
    }
}
