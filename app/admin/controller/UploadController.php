<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

declare(strict_types=1);

namespace app\admin\controller;

use support\Request;
use support\Response;

#[\erikwang2013\apidoc\annotation\Title('文件上传')]
#[\erikwang2013\apidoc\annotation\Group('系统管理')]

class UploadController extends BaseController
{
    private array $allowExts = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'xlsx', 'docx'];
    private int $maxSize = 10 * 1024 * 1024;

    /**
     * 文件上传
     * })
     */
    #[\erikwang2013\apidoc\annotation\Title('文件上传')]
    #[\erikwang2013\apidoc\annotation\Desc('上传文件到服务器，支持jpg/jpeg/png/gif/pdf/xlsx/docx格式，最大10MB')]
    #[\erikwang2013\apidoc\annotation\Url('/admin/v1/upload')]
    #[\erikwang2013\apidoc\annotation\Method('POST')]
    #[\erikwang2013\apidoc\annotation\Author('erik')]
    #[\erikwang2013\apidoc\annotation\Tag('上传管理')]
    #[\erikwang2013\apidoc\annotation\Param(name:'file', type:'file', require:true, desc:'上传文件(最大10MB)')]
    #[\erikwang2013\apidoc\annotation\Returned('code', type:'int', desc:'业务代码,0=成功')]
    #[\erikwang2013\apidoc\annotation\Returned('message', type:'string', desc:'业务信息')]
    #[\erikwang2013\apidoc\annotation\Returned('url', type:'string', desc:'文件访问相对路径')]

    public function upload(Request $request): Response
    {
        $file = $request->file('file');
        if (!$file) {
            return $this->fail($this->trans('Please select a file'), 422);
        }

        if (!$file->isValid()) {
            return $this->fail($this->trans('File upload failed'), 500);
        }

        $ext = strtolower($file->getUploadExtension() ?: 'bin');
        if (!in_array($ext, $this->allowExts, true)) {
            return $this->fail($this->trans('Unsupported file type: .') . $ext, 422);
        }

        // 嗅探真实 MIME，防止伪造扩展名上传可执行内容
        $mimeMap = [
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'gif' => ['image/gif'],
            'pdf' => ['application/pdf'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        ];
        $realMime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        if (!$realMime || !in_array($realMime, $mimeMap[$ext] ?? [], true)) {
            return $this->fail($this->trans('File content does not match the file extension; upload rejected'), 422);
        }

        if ($file->getSize() > $this->maxSize) {
            return $this->fail($this->trans('File size must not exceed 10MB'), 422);
        }

        $dateDir = date('Y-m-d');
        $filename = md5(uniqid((string) mt_rand(), true)) . '.' . $ext;
        $relativePath = "/upload/{$dateDir}/{$filename}";
        // 多节点/负载均衡：UPLOAD_ROOT 指向共享存储（Nginx 需把 /upload 映射到同一目录）
        $uploadRoot = rtrim((string) (getenv('UPLOAD_ROOT') ?: public_path() . '/upload'), '/');
        $absoluteDir = $uploadRoot . "/{$dateDir}";

        if (!is_dir($absoluteDir)) {
            mkdir($absoluteDir, 0755, true);
        }

        $file->move($absoluteDir . '/' . $filename);

        return $this->success(['url' => $relativePath], $this->trans('Upload successful'));
    }
}
