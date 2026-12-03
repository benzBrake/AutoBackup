# AutoBackup

Typecho 数据库自动备份插件，支持将同一份备份发送至邮箱、上传至 WebDAV，或同时投递到两个目标。

## 使用

1. 启用插件并进入设置页，选择需要备份的数据表。
2. 在“发送邮件”和“WebDAV”标签页中配置并启用至少一个备份目标。
3. 将设置页显示的备份调用地址加入计划任务。

WebDAV 使用 HTTP Basic Auth，通过 `MKCOL` 自动创建远端目录，并通过 `PUT` 上传备份文件。PHP 需要启用 cURL 扩展。

设置页“公告”区展示版本检查结果：发现新版本时给出“查看更新日志 / 前往下载 / 忽略此版本”操作，“更新日志”标签页展示 releases.pp.ua 的历史版本说明；备份接口执行成功后会静默刷新一次版本缓存（12 小时 TTL，网络异常时沿用旧缓存）。

## 发版流程

更新日志的唯一来源是仓库根目录的 `CHANGELOG.md`（Keep a Changelog 格式），全部版本经由 [releases.pp.ua](https://releases.pp.ua) 发布：

1. 修改 `CHANGELOG.md`，补好对应版本小节；同步修改 `Plugin.php` 头部 `@version`，两者必须一致。
2. 提交后打标签并推送：`git tag v1.4.1 && git push origin v1.4.1`。
3. GitHub Action（`.github/workflows/auto-release.yml`）自动执行：校验标签与 `@version` 一致 → 从 `CHANGELOG.md` 提取该版本日志 → `tools/pack-original.ps1` 打包 → 创建 GitHub Release 并附 zip → 调用 ReleaseCenter API 发布该版本日志。
4. 发布完成后，插件设置页的“公告”与“更新日志”会在缓存过期后自动同步，无需改插件代码。

仓库需预先配置 Secret `RELEASE_API_KEY`（ReleaseCenter 签发的 API 密钥，格式 `sk_`）。手动重跑：在 Actions 页对该 workflow 选择已存在的标签运行。同版本重复发布会走 ReleaseCenter 的合并式更新并重新发布。

如果对你有用，请 Star。
